<?php
/**
 * Test-only: a mail server on 127.0.0.1 that records what it is given.
 *
 * Arguments: certificate+key file, file to write the port to, delivery log and,
 * optionally, a folder that each message is written to as it arrived.
 * A recipient containing "refuse" is turned away ("latin1" adds a reply that is
 * not UTF-8); one containing "slow" is accepted two seconds late; one containing
 * "dribble" gets a reply that never ends, a little at a time. It serves one connection at a time.
 */

[, $certificate, $portFile, $log] = $argv;
$mailbox = $argv[4] ?? null;

$context = stream_context_create(['ssl' => ['local_cert' => $certificate]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
$port = substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
file_put_contents($portFile . '.new', $port);
rename($portFile . '.new', $portFile);

while (true) {
    $client = @stream_socket_accept($server, -1);
    if (!$client || !@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        continue;
    }
    $say = static fn (string $line) => fwrite($client, $line . "\r\n");
    $say('220 stand-in');
    $to = '';
    while (($line = fgets($client)) !== false) {
        $command = strtoupper(substr($line, 0, 4));
        if ($command === 'EHLO') {
            $say('250 AUTH LOGIN');
        } elseif ($command === 'AUTH') {
            $say('334 VXNlcm5hbWU6');
            fgets($client);
            $say('334 UGFzc3dvcmQ6');
            fgets($client);
            $say('235 ok');
        } elseif ($command === 'RCPT') {
            $to = preg_match('/<(.*)>/', $line, $m) ? $m[1] : '';
            if (str_contains($to, 'dribble')) {
                while (@fwrite($client, '2') !== false && !feof($client)) {
                    usleep(200000);
                }
                break;
            }
            $say(str_contains($to, 'refuse')
                ? (str_contains($to, 'latin1') ? "550 Bo\xEEte pleine " . str_repeat('x', 400) : '550 no')
                : '250 ok');
        } elseif ($command === 'DATA') {
            $say('354 go');
            $message = '';
            while (($data = fgets($client)) !== false && $data !== ".\r\n") {
                $message .= str_starts_with($data, '..') ? substr($data, 1) : $data;
            }
            if ($mailbox !== null) {
                file_put_contents(sprintf('%s/%06d.eml', $mailbox, count(glob($mailbox . '/*.eml'))), $message);
            }
            file_put_contents($log, $to . "\n", FILE_APPEND);
            if (str_contains($to, 'slow')) {
                sleep(2);
            }
            $say('250 queued');
        } elseif ($command === 'QUIT') {
            $say('221 bye');
            break;
        } else {
            $say('250 ok');
        }
    }
    fclose($client);
}
