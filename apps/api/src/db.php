<?php
declare(strict_types=1);

/** Koneksi MySQL. Nilai bawaan cocok untuk Laragon/XAMPP dan bisa diganti lewat variabel lingkungan. */
function connect(): PDO
{
    $env = fn(string $key, string $default) => ($v = getenv($key)) === false ? $default : $v;
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $env('DB_HOST', '127.0.0.1'), $env('DB_PORT', '3306'), $env('DB_NAME', 'fleffy_prd_only'),
    );
    // Database online (TiDB Cloud) wajib memakai koneksi terenkripsi: isi DB_SSL=1.
    $ssl = $env('DB_SSL', '') === '1';
    return new PDO($dsn, $env('DB_USER', 'root'), $env('DB_PASS', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => true,
    ] + ($ssl ? [PDO::MYSQL_ATTR_SSL_CA => __DIR__ . '/../certs/isrg-root-x1.pem'] : []));
}
