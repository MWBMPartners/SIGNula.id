<?php
/**
 * Test-only: accepts connections on 127.0.0.1 and never says anything.
 *
 * Arguments: file to write the port to, file to add a line to per connection.
 */

[, $portFile, $log] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($portFile . '.new', substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
rename($portFile . '.new', $portFile);

$held = [];
while (true) {
    if ($client = @stream_socket_accept($server, -1)) {
        $held[] = $client; // kept open, or the other end would be told
        file_put_contents($log, "connected\n", FILE_APPEND);
    }
}
