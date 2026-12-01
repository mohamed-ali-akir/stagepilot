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

$tlsServer = null;
$tlsPort = 0;

beforeAll(function () use (&$tlsServer, &$tlsPort) {
    // a self-signed certificate made for this test only (a minimal openssl.cnf: Windows has none by default)
    $dir = sys_get_temp_dir().'/stagepilot-tls-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/openssl.cnf", "[req]\ndistinguished_name = dn\n[dn]\n");
    $options = ['config' => "$dir/openssl.cnf", 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $key = openssl_pkey_new($options);
    $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options), null, $key, 1, $options);
    openssl_x509_export_to_file($certificate, "$dir/cert.pem");
    openssl_pkey_export_to_file($key, "$dir/key.pem", null, $options);

    // the server greets like IMAP and SMTP at once ("* OK" and "220"): each client only reads the line it expects
    file_put_contents("$dir/server.php", <<<'PHP'
        <?php
        $context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'local_pk' => $argv[2]]]);
        $server = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        echo 'listening on ', stream_socket_get_name($server, false), "\n";
        while (true) {
            $client = @stream_socket_accept($server, 60);
            if ($client) {
                @fwrite($client, "* OK 220 ready\r\n");
                @fclose($client);
            }
        }
        PHP);

    $tlsServer = new Process([PHP_BINARY, "$dir/server.php", "$dir/cert.pem", "$dir/key.pem"]);
    $tlsServer->start();
    $tlsServer->waitUntil(fn (string $type, string $output) => str_contains($output, 'listening on'));
    preg_match('/:(\d+)/', $tlsServer->getOutput(), $match);
    $tlsPort = (int) $match[1];
});

afterAll(function () use (&$tlsServer) {
    $tlsServer?->stop(0);
});

it('refuses an SMTP server whose certificate is not trusted', function () use (&$tlsPort) {
    $transport = tlsMailbox()->smtp();
    $stream = $transport->getStream();
    assert($stream instanceof SocketStream);
    $stream->setHost('127.0.0.1')->setPort($tlsPort);

    expect(thrownBy(fn () => $transport->start()))->toContain('certificate verify failed');
});

it('refuses an IMAP server whose certificate is not trusted', function () use (&$tlsPort) {
    $client = tlsMailbox()->imapUnconnected();
    $client->host = '127.0.0.1';
    $client->port = $tlsPort;

    expect(thrownBy(fn () => $client->connect()))->toContain('certificate verify failed');
});

// Control: the same connections with the check turned off get past TLS, so the refusals above come from the
// certificate check and not from a test server that does not work.
it('reaches the test server when the certificate check is turned off', function () use (&$tlsPort) {
    $transport = tlsMailbox()->smtp();
    $stream = $transport->getStream();
    assert($stream instanceof SocketStream);
    $stream->setHost('127.0.0.1')->setPort($tlsPort)->setStreamOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $client = tlsMailbox()->imapUnconnected();
    $client->host = '127.0.0.1';
    $client->port = $tlsPort;
    $client->validate_cert = false;

    // SMTP reads the greeting (then refuses it: it is not a real server); IMAP reads it and tries to log in
    expect(thrownBy(fn () => $transport->start()))->toContain('220 ready')->not->toContain('certificate')
        ->and(thrownBy(fn () => $client->connect()))->toContain('failed to authenticate')->not->toContain('certificate');
});
