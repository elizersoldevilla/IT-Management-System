<?php
// Smoke check: php -l every PHP file. No DB / web server needed.
// Usage: php scripts/lint.php   (exit 1 on any syntax error)
$root = dirname(__DIR__);
$dirs = ['public', 'includes', 'config', 'views', 'scripts'];
$fail = 0; $count = 0;
foreach ($dirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir"));
    foreach ($it as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $count++;
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $out, $code);
            if ($code !== 0) { $fail++; echo implode("\n", $out) . "\n"; }
        }
    }
}
echo "Linted $count PHP files, $fail failures.\n";
exit($fail ? 1 : 0);
