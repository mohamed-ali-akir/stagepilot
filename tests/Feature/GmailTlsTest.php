<?php

use App\Services\Mail\GmailMailbox;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Process\Process;
use Webklex\PHPIMAP\Client;

// The app password travels to Gmail over SMTP and IMAP. Both connections must check the certificate of the
// server: otherwise anybody on the way (public Wi-Fi, a hostile network) could pose as Gmail and read it.
// The proof: the same connections, sent to a local TLS server whose certificate nobody signed, are refused.

/** GmailMailbox with its SMTP and IMAP builders made public, to point them at the local server. */
function tlsMailbox(): GmailMailbox
{
    return new class extends GmailMailbox
    {
        public function smtp(): EsmtpTransport
        {
            return $this->smtpTransport('etudiant@exemple.test', 'abcd efgh ijkl mnop');
        }

        public function imapUnconnected(): Client
        {
            return $this->imapClient('etudiant@exemple.test', 'abcd efgh ijkl mnop');
        }
    };
}

/** Every message of the exception and of the ones it wraps: the TLS error is often the innermost one. */
function errorChain(Throwable $e): string
{
    $messages = [];
    for (; $e !== null; $e = $e->getPrevious()) {
        $messages[] = $e->getMessage();
    }

    return implode(' | ', $messages);
}

/** Runs the callback and gives the messages of what it threw ('' if it threw nothing). */
function thrownBy(callable $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return errorChain($e);
    }

    return '';
}

/** @var array<string, Process> one local TLS server per protocol */
$tlsServers = [];
/** @var array<string, int> */
$tlsPorts = [];

beforeAll(function () use (&$tlsServers, &$tlsPorts) {
    // a self-signed certificate made for this test only (a minimal openssl.cnf: Windows has none by default)
    $dir = sys_get_temp_dir().'/stagepilot-tls-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/openssl.cnf", "[req]\ndistinguished_name = dn\n[dn]\n");
    $options = ['config' => "$dir/openssl.cnf", 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $key = openssl_pkey_new($options);
    $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options), null, $key, 1, $options);
    openssl_x509_export_to_file($certificate, "$dir/cert.pem");
    openssl_pkey_export_to_file($key, "$dir/key.pem", null, $options);

    // The server sends the greeting of its protocol, then refuses every command, and keeps each
    // connection open until the client closes it: a client that writes to a closed connection (IMAP logs out
    // when it is destroyed) would end the test with a "broken pipe" warning.
    file_put_contents("$dir/server.php", <<<'PHP'
        <?php
        $context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'local_pk' => $argv[2]]]);
        $server = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        echo 'listening on ', stream_socket_get_name($server, false), "\n";
        $clients = [];
        while (true) {
            $read = [$server, ...array_values($clients)];
            $write = $except = null;
            if (! @stream_select($read, $write, $except, 60)) {
                continue;
            }
            foreach ($read as $stream) {
                if ($stream === $server) {
                    // a client that refuses the certificate fails here, during the TLS handshake
                    if ($client = @stream_socket_accept($server, 5)) {
                        @fwrite($client, $argv[3]."\r\n");
                        $clients[(int) $client] = $client;
                    }
                } elseif (($line = @fgets($stream)) === false) {
                    @fclose($stream);
                    unset($clients[(int) $stream]);
                } else {
                    // SMTP answers with a code ("554 NO refused"), IMAP with the tag of the command ("A1 NO refused")
                    @fwrite($stream, ($argv[4] ?? strtok($line, ' '))." NO refused\r\n");
                }
            }
        }
        PHP);

    foreach (['smtp' => ['220 ready', '554'], 'imap' => ['* OK ready']] as $protocol => $answers) {
        $server = new Process([PHP_BINARY, "$dir/server.php", "$dir/cert.pem", "$dir/key.pem", ...$answers]);
        $server->start();
        $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'listening on'));
        preg_match('/:(\d+)/', $server->getOutput(), $match);
        $tlsServers[$protocol] = $server;
        $tlsPorts[$protocol] = (int) $match[1];
    }
});

afterAll(function () use (&$tlsServers) {
    foreach ($tlsServers as $server) {
        $server->stop(0);
    }
});

/** The SMTP transport of GmailMailbox, sent to the local server. */
function localSmtp(int $port): EsmtpTransport
{
    $transport = tlsMailbox()->smtp();
    $stream = $transport->getStream();
    assert($stream instanceof SocketStream);
    $stream->setHost('127.0.0.1')->setPort($port);

    return $transport;
}

/** The IMAP client of GmailMailbox, sent to the local server. */
function localImap(int $port): Client
{
    $client = tlsMailbox()->imapUnconnected();
    $client->host = '127.0.0.1';
    $client->port = $port;

    return $client;
}

it('refuses an SMTP server whose certificate is not trusted', function () use (&$tlsPorts) {
    $transport = localSmtp($tlsPorts['smtp']);

    expect(thrownBy(fn () => $transport->start()))->toContain('certificate verify failed');
});

it('refuses an IMAP server whose certificate is not trusted', function () use (&$tlsPorts) {
    $client = localImap($tlsPorts['imap']);

    expect(thrownBy(fn () => $client->connect()))->toContain('certificate verify failed');
});

// Control: the same connections with the check turned off get past TLS, so the refusals above come from the
// certificate check and not from a test server that does not work.
it('reaches the test servers when the certificate check is turned off', function () use (&$tlsPorts) {
    $transport = localSmtp($tlsPorts['smtp']);
    $stream = $transport->getStream();
    assert($stream instanceof SocketStream);
    $stream->setStreamOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $client = localImap($tlsPorts['imap']);
    $client->validate_cert = false;

    // both read the greeting, then the server refuses their first command (EHLO / LOGIN)
    expect(thrownBy(fn () => $transport->start()))->toContain('NO refused')->not->toContain('certificate')
        ->and(thrownBy(fn () => $client->connect()))->toContain('NO refused')->not->toContain('certificate');
});
