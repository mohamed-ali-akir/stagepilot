<?php

// Sets one variable in the server's .env from STDIN, so a secret never appears in a command line or a log.
// Usage on the server: <value on stdin> | php deploy/set_env.php NAME
$name = $argv[1] ?? '';
if (! preg_match('/^[A-Z][A-Z0-9_]*$/', $name)) {
    fwrite(STDERR, "nom de variable invalide\n");
    exit(1);
}
// Windows PowerShell adds a BOM when it pipes text to a program
$value = trim(str_replace("\u{FEFF}", '', (string) stream_get_contents(STDIN)));
if ($value === '' || preg_match('/\s|"|\'/', $value)) {
    fwrite(STDERR, "valeur vide ou invalide\n");
    exit(1);
}

$file = __DIR__.'/../.env';
$env = file_get_contents($file);
// Between single quotes, phpdotenv reads the value as it is. Without quotes, « ${OTHER} » would be replaced by
// another variable and everything after a « # » would be dropped as a comment (a password can hold both).
$line = $name."='".$value."'";
$env = preg_match('/^'.$name.'=.*$/m', $env)
    ? preg_replace('/^'.$name.'=.*$/m', str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $env)
    : rtrim($env)."\n".$line."\n";
file_put_contents($file, $env);
echo "$name mis à jour\n";
