<?php
declare(strict_types=1);

/**
 * Koneksi MySQL. Nilai bawaan cocok untuk Laragon/XAMPP dan bisa diganti lewat variabel DB_*.
 * Di Vercel, integrasi TiDB Cloud mengisi TIDB_* secara otomatis dan koneksinya wajib terenkripsi.
 */
function connect(): PDO
{
    $tidb = getenv('TIDB_HOST') !== false;
    $env = fn(string $key, string $tidbKey, string $default) => ($v = getenv($tidb ? $tidbKey : $key)) === false ? $default : $v;
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $env('DB_HOST', 'TIDB_HOST', '127.0.0.1'), $env('DB_PORT', 'TIDB_PORT', '3306'), $env('DB_NAME', 'TIDB_DATABASE', 'fleffy_prd_only'),
    );
    return new PDO($dsn, $env('DB_USER', 'TIDB_USER', 'root'), $env('DB_PASS', 'TIDB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => true,
    ] + ($tidb ? [PDO::MYSQL_ATTR_SSL_CA => __DIR__ . '/../certs/isrg-root-x1.pem'] : []));
}
