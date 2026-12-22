<?php
/** A minimal IMAP4rev1 fixture server for communications tests: accepts one connection at a time, in a loop, until killed. */
declare(strict_types=1);

$port = (int) getenv('LJHOLIDAY_IMAP_PORT');
$messagesDir = (string) getenv('LJHOLIDAY_IMAP_MESSAGES_DIR');
$expectedUser = (string) getenv('LJHOLIDAY_IMAP_USER');
$expectedPass = (string) getenv('LJHOLIDAY_IMAP_PASS');

$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Could not bind IMAP fixture: {$errstr}\n");
    exit(1);
}

function fixtureReadLine($socket): string
{
    $line = fgets($socket, 8192);

    return $line === false ? '' : rtrim($line, "\r\n");
}

function fixtureHandleConnection($client, string $messagesDir, string $expectedUser, string $expectedPass): void
{
    fwrite($client, "* OK IMAP4rev1 ljholiday fixture ready\r\n");

    while (!feof($client)) {
        $line = fixtureReadLine($client);
        if ($line === '') {
            continue;
        }

        [$tag, $rest] = array_pad(explode(' ', $line, 2), 2, '');
        $rest = (string) $rest;
        $command = strtoupper((string) strtok($rest, ' '));

        if ($command === 'LOGIN') {
            preg_match('/"((?:[^"\\\\]|\\\\.)*)"\s+"((?:[^"\\\\]|\\\\.)*)"/', $rest, $match);
            $user = stripslashes($match[1] ?? '');
            $pass = stripslashes($match[2] ?? '');
            fwrite($client, ($user === $expectedUser && $pass === $expectedPass)
                ? "{$tag} OK LOGIN completed\r\n"
                : "{$tag} NO authentication failed\r\n");
        } elseif ($command === 'SELECT') {
            fwrite($client, "{$tag} OK [READ-WRITE] SELECT completed\r\n");
        } elseif ($command === 'UID' && preg_match('/^UID\s+SEARCH\s+UNSEEN/i', $rest)) {
            $uids = [];
            foreach (glob($messagesDir . '/*.eml') ?: [] as $file) {
                $uid = (int) basename($file, '.eml');
                if (!is_file($messagesDir . "/{$uid}.seen")) {
                    $uids[] = $uid;
                }
            }
            sort($uids);
            fwrite($client, '* SEARCH ' . implode(' ', $uids) . "\r\n");
            fwrite($client, "{$tag} OK SEARCH completed\r\n");
        } elseif ($command === 'UID' && preg_match('/^UID\s+FETCH\s+(\d+)/i', $rest, $match)) {
            $uid = (int) $match[1];
            $body = (string) file_get_contents($messagesDir . "/{$uid}.eml");
            fwrite($client, "* 1 FETCH (UID {$uid} BODY[] {" . strlen($body) . "}\r\n{$body})\r\n");
            fwrite($client, "{$tag} OK FETCH completed\r\n");
        } elseif ($command === 'UID' && preg_match('/^UID\s+STORE\s+(\d+)/i', $rest, $match)) {
            touch($messagesDir . '/' . $match[1] . '.seen');
            fwrite($client, "{$tag} OK STORE completed\r\n");
        } elseif ($command === 'LOGOUT') {
            fwrite($client, "* BYE logging out\r\n{$tag} OK LOGOUT completed\r\n");

            break;
        } else {
            fwrite($client, "{$tag} BAD unrecognized command\r\n");
        }
    }

    fclose($client);
}

while (true) {
    $client = stream_socket_accept($server, -1);
    if ($client === false) {
        break;
    }
    fixtureHandleConnection($client, $messagesDir, $expectedUser, $expectedPass);
}
