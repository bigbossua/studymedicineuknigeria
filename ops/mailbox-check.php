<?php

use App\Models\Lead;
use App\Support\LeadReplyDraft;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;

// Read-only review of the leads and the business mailbox, run from the app root on the server by
// .github/workflows/mailbox-check.yml. It reads the leads table and signs in over IMAP with the site's own mail settings
// (EXAMINE and BODY.PEEK only: no flag, folder or message changes, nothing sent). The repository and its logs are
// public, so the log carries only lead numbers, dates, statuses and counts: for each lead, replies found in the sent
// folder, messages received from them and the staff "New lead" alert. Names, addresses, answers, draft replies and the
// correspondence leave the server only encrypted to the RSA public key in PUBKEY_B64 (AES-256-CBC, key wrapped with
// RSA-OAEP). An extra correspondent who is not a lead can be followed by sha256(SALT . lower-case address) in HASH.
//   PUBKEY_B64=... DAYS=120 [SALT=... HASH=<64 hex>] php ops/mailbox-check.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! class_exists(LeadReplyDraft::class) && getenv('CLASS_PATH')) {
    require getenv('CLASS_PATH'); // the release on the server predates the class: use the copy sent with the workflow
}

$salt = (string) getenv('SALT');
$want = strtolower((string) getenv('HASH'));
$days = max(1, (int) (getenv('DAYS') ?: 120));
$pub = openssl_pkey_get_public((string) base64_decode((string) getenv('PUBKEY_B64')));
if (! $pub) {
    echo "check: public key missing\n";
    exit(2);
}
$hashOk = $salt !== '' && preg_match('/^[0-9a-f]{64}$/', $want);

$leads = Lead::orderBy('id')->get();
$label = [];
foreach ($leads as $l) {
    $label[strtolower(trim($l->email))] = 'lead #'.$l->id;
}
$who = function (string $a) use ($label, $hashOk, $salt, $want): ?string {
    $a = strtolower(trim($a));

    return $label[$a] ?? ($hashOk && hash('sha256', $salt.$a) === $want ? 'correspondent' : null);
};
$stats = [];
$bump = function (string $who, string $kind, ?Carbon $when) use (&$stats) {
    $stats[$who][$kind]['n'] = ($stats[$who][$kind]['n'] ?? 0) + 1;
    if ($when && (! isset($stats[$who][$kind]['last']) || $when->gt($stats[$who][$kind]['last']))) {
        $stats[$who][$kind]['last'] = $when;
    }
    if ($when && (! isset($stats[$who][$kind]['first']) || $when->lt($stats[$who][$kind]['first']))) {
        $stats[$who][$kind]['first'] = $when;
    }
};

$user = (string) config('mail.mailers.smtp.username');
$pass = (string) config('mail.mailers.smtp.password');
$host = preg_replace('/^smtp\./', 'imap.', (string) config('mail.mailers.smtp.host'));
$s = @stream_socket_client("ssl://{$host}:993", $errno, $errstr, 20);
if (! $s) {
    echo "imap: connection FAILED ({$errno})\n";
    exit(3);
}
stream_set_timeout($s, 60);
fgets($s);
$tag = 0;
$cmd = function (string $c) use ($s, &$tag): array {
    $t = 'A'.(++$tag);
    fwrite($s, "{$t} {$c}\r\n");
    $out = [];
    $cur = '';
    while (($line = fgets($s)) !== false) {
        $cur .= $line;
        if (preg_match('/\{(\d+)\}\r\n$/', $line, $m)) {
            $need = (int) $m[1];
            while ($need > 0 && ($chunk = fread($s, min(8192, $need))) !== false && $chunk !== '') {
                $cur .= $chunk;
                $need -= strlen($chunk);
            }

            continue;
        }
        $out[] = $cur;
        $cur = '';
        if (str_starts_with($line, "{$t} ")) {
            break;
        }
    }

    return $out;
};
$ok = fn (array $r) => (bool) preg_match('/^A\d+ OK/', (string) end($r));
$q = fn (string $v) => '"'.addcslashes($v, '"\\').'"';
$addrs = function (string $text): array {
    preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $text, $m);

    return array_values(array_unique(array_map('strtolower', $m[0])));
};

$login = $cmd('LOGIN '.$q($user).' '.$q($pass));
if (! $ok($login)) {
    echo 'imap: sign-in FAILED: '.preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+/', '[email]', mb_substr(trim((string) end($login)), 0, 120))."\n";
    exit(4);
}
echo "imap: sign-in OK\n";

$folders = [];
foreach ($cmd('LIST "" "*"') as $l) {
    if (preg_match('/^\* LIST \(([^)]*)\) (?:"[^"]*"|NIL) (?:"((?:[^"\\\\]|\\\\.)*)"|(\S+))/', $l, $m)) {
        $folders[] = ['name' => stripcslashes($m[2] !== '' ? $m[2] : ($m[3] ?? '')), 'flags' => $m[1]];
    }
}
echo 'folders: '.implode(', ', array_column($folders, 'name'))."\n";

$since = now()->subDays($days)->format('j-M-Y');
$found = [];
$alerts = [];
$bounces = [];
foreach ($folders as $f) {
    if (str_contains($f['flags'], '\\Noselect')) {
        continue;
    }
    $isSent = str_contains($f['flags'], '\\Sent') || preg_match('/sent/i', $f['name']);
    $isDraft = str_contains($f['flags'], '\\Drafts') || preg_match('/draft/i', $f['name']);
    $isTrash = str_contains($f['flags'], '\\Trash') || preg_match('/trash|deleted/i', $f['name']);
    $total = 0;
    foreach ($cmd('EXAMINE '.$q($f['name'])) as $l) {
        if (preg_match('/^\* (\d+) EXISTS/', $l, $m)) {
            $total = (int) $m[1];
        }
    }
    $seqs = [];
    foreach ($cmd('SEARCH SINCE '.$since) as $l) {
        if (str_starts_with($l, '* SEARCH')) {
            $seqs = array_values(array_filter(explode(' ', trim(substr($l, 8)))));
        }
    }
    $recent48 = 0;
    foreach (array_chunk($seqs, 200) as $chunk) {
        foreach ($cmd('FETCH '.implode(',', $chunk).' (UID INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM TO CC BCC SUBJECT)])') as $l) {
            if (! preg_match('/^\* (\d+) FETCH .*UID (\d+)/s', $l, $m)) {
                continue;
            }
            preg_match('/INTERNALDATE "([^"]+)"/', $l, $d);
            $when = isset($d[1]) ? Carbon::parse($d[1])->utc() : null;
            preg_match('/^From:(.*(?:\r\n[ \t].*)*)/mi', $l, $fr);
            preg_match_all('/^(?:To|Cc|Bcc):(.*(?:\r\n[ \t].*)*)/mi', $l, $to);
            preg_match('/^Subject:(.*(?:\r\n[ \t].*)*)/mi', $l, $sub);
            $subject = iconv_mime_decode(trim($sub[1] ?? ''), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: '';
            $from = $addrs($fr[1] ?? '');
            $rcpt = $addrs(implode(' ', $to[1] ?? []));
            if ($when && $when->gt(now()->subHours(48))) {
                $recent48++;
            }
            $hits = [];
            foreach ($rcpt as $a) {
                if ($w = $who($a)) {
                    $hits[$w] = $isDraft ? 'draft' : ($isSent ? 'sent' : ($isTrash ? 'trash' : 'to'));
                }
            }
            foreach ($from as $a) {
                if ($w = $who($a)) {
                    $hits[$w] = $isTrash ? 'trash' : 'from';
                }
            }
            $isAlert = str_starts_with($subject, '[SMUKN] New lead');
            $isBounce = (bool) array_filter($from, fn ($a) => preg_match('/^(mailer-daemon|postmaster)@/', $a))
                || preg_match('/undeliver|delivery status|delivery fail|returned mail|not delivered|failure notice/i', $subject);
            if ($isAlert || $isBounce) {
                $body = implode('', $cmd('FETCH '.$m[1].' (BODY.PEEK[TEXT]<0.60000>)'));
                $named = array_values(array_filter(array_map($who, $addrs(quoted_printable_decode($body)))));
                if ($isAlert) {
                    // the Date header is stamped when the queue worker sent it; the arrival time is the mailbox's own
                    $hd = implode('', $cmd('FETCH '.$m[1].' (BODY.PEEK[HEADER.FIELDS (DATE)])'));
                    $sentAt = preg_match('/^Date:\s*(.+)$/mi', $hd, $dh) ? Carbon::parse(trim($dh[1]))->utc() : null;
                    $alerts[] = ['when' => $when, 'sent' => $sentAt, 'folder' => $f['name'], 'for' => $named[0] ?? 'unknown'];
                    foreach (array_unique($named) as $w) {
                        $bump($w, 'alert', $when);
                    }
                } else {
                    $bounces[] = ['when' => $when, 'folder' => $f['name'], 'names' => array_unique($named)];
                    foreach (array_unique($named) as $w) {
                        $bump($w, 'bounce', $when);
                    }
                }
            }
            foreach ($hits as $w => $kind) {
                $bump($w, $kind, $when);
                if (count($found) >= 80) {
                    continue;
                }
                $raw = implode('', $cmd('FETCH '.$m[1].' (BODY.PEEK[]<0.40000>)'));
                $found[] = "=== {$w} {$kind} folder={$f['name']} uid={$m[2]} at ".$when?->format('Y-m-d H:i:s')." UTC\n".$raw;
            }
        }
    }
    echo "folder {$f['name']}: {$total} messages, ".count($seqs)." in the last {$days} days, {$recent48} in the last 48 hours\n";
}
$cmd('LOGOUT');

$fmt = fn (?Carbon $c) => $c ? $c->format('Y-m-d H:i').' UTC' : '-';
$part = function (string $w, string $k, string $name) use (&$stats, $fmt) {
    $x = $stats[$w][$k] ?? null;

    return $name.' '.($x ? $x['n'].' (first '.$fmt($x['first']).', last '.$fmt($x['last']).')' : '0');
};
echo 'leads: '.$leads->count()."\n";
foreach ($leads as $l) {
    $w = 'lead #'.$l->id;
    echo "{$w}: created ".$fmt($l->created_at->copy()->utc()).", status {$l->status}, tier ".($l->eligibility_result['tier'] ?? '-').', intake '.($l->eligibility_answers['intake_year'] ?? '-')
        .'; '.$part($w, 'sent', 'replies in sent').'; '.$part($w, 'from', 'received from them').'; '.$part($w, 'draft', 'drafts').'; '.$part($w, 'alert', 'staff alerts').'; '.$part($w, 'bounce', 'bounces')."\n";
}
if ($hashOk) {
    $w = 'correspondent';
    echo "correspondent: {$part($w, 'sent', 'sent')}; {$part($w, 'from', 'received from them')}; {$part($w, 'draft', 'drafts')}; {$part($w, 'bounce', 'bounces')}\n";
}
echo 'staff new-lead alerts: '.count($alerts).($alerts ? ' ('.implode('; ', array_map(fn ($a) => $a['for'].' sent '.$fmt($a['sent']).', arrived '.$fmt($a['when']), $alerts)).')' : '')."\n";
echo 'bounces: '.count($bounces).($bounces ? ' ('.implode('; ', array_map(fn ($b) => $fmt($b['when']).' '.($b['names'] ? implode(',', $b['names']) : 'other recipient'), $bounces)).')' : '')."\n";

$payload = json_encode(['leads' => $leads->map(fn ($l) => [
    'id' => $l->id, 'created_utc' => $l->created_at->copy()->utc()->toDateTimeString(), 'status' => $l->status,
    'name' => $l->name, 'email' => $l->email, 'phone' => $l->phone, 'whatsapp' => $l->whatsapp, 'source' => $l->source_page,
    'answers' => $l->eligibility_answers, 'result' => $l->eligibility_result, 'draft' => $l->eligibility_result && class_exists(LeadReplyDraft::class) ? LeadReplyDraft::for($l, $l->status === 'new' && $l->created_at->diffInWeekdays(now()) > 2) : null,
])->all()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n".implode("\n", $found);
$key = random_bytes(32);
$iv = random_bytes(16);
$data = openssl_encrypt($payload, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
openssl_public_encrypt($key, $wrapped, $pub, OPENSSL_PKCS1_OAEP_PADDING);
echo 'enc-key='.base64_encode($wrapped)."\n";
echo 'enc-iv='.base64_encode($iv)."\n";
foreach (str_split(base64_encode($data), 4000) as $chunk) {
    echo 'enc-data='.$chunk."\n";
}
$beat = Cache::get('scheduler.heartbeat');
echo 'queue: scheduler last ran '.($beat ? round((time() - (int) $beat) / 60).' min ago' : 'never').', jobs waiting '.DB::table('jobs')->count().', failed '.DB::table('failed_jobs')->count()."\n";
foreach (glob(storage_path('logs/laravel-*.log')) as $log) {
    if (filemtime($log) < time() - 21 * 86400) {
        continue;
    }
    foreach (file($log) as $line) {
        if (preg_match('/^\[([0-9-]+ [0-9:]+)\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.{0,160})/', $line, $e)) {
            echo 'log error '.$e[1].' '.$e[2].': '.mb_substr(preg_replace(['/\'[^\']*\'|"[^"]*"/', '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '#/home/[^/ ]+#', '/\(SQL:.*$|\(Connection:.*$/'], ['…', '[email]', '~', ''], $e[3]), 0, 90)."\n";
        }
    }
}
echo 'checked at '.now()->utc()->format('Y-m-d H:i:s')." UTC\n";
