<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

// Prints its port, then answers every HTTPS request with "ok" using the certificate file given as argument.
// Stops when its stdin closes, so it never outlives the test run.

$context = stream_context_create(['ssl' => ['local_cert' => $argv[1]]]);
$server = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n";

do {
    $read = [$server, STDIN];
    $write = $except = null;
    stream_select($read, $write, $except, null);

    // accept returns false when the client rejects the certificate
    if (in_array($server, $read, true) && $client = @stream_socket_accept($server)) {
        // closing with the request unread would reset the connection
        while (trim((string) fgets($client)) !== '') {
        }
        fwrite($client, "HTTP/1.0 200 OK\r\nContent-Length: 2\r\n\r\nok");
        fclose($client);
    }
} while (!in_array(STDIN, $read, true));
