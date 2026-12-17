<?php
declare(strict_types=1);

/**
 * API Fleffy.
 *   GET /api/data  → { revision, data }
 *   PUT /api/data  ← { revision, data, reset? }  → { revision }
 */
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/Rules.php';
require __DIR__ . '/../src/Repository.php';

// Data yang tidak lengkap harus menjadi error, bukan peringatan yang terlewat.
set_error_handler(fn($no, $msg, $file, $line) => throw new ErrorException($msg, 0, $no, $file, $line));

function reply(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/api/data') reply(404, ['error' => 'Alamat tidak ditemukan.']);

try {
    $repo = new Repository(connect());
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            reply(200, $repo->load());
        case 'PUT':
            $body = json_decode(file_get_contents('php://input'), true);
            if (!is_array($body) || !is_int($body['revision'] ?? null) || !is_array($body['data']['orders'] ?? null) || !is_array($body['data']['settings'] ?? null)) {
                reply(400, ['error' => 'Format data tidak valid.']);
            }
            reply(200, ['revision' => $repo->save($body['data'], $body['revision'], ($body['reset'] ?? false) === true)]);
        default:
            header('Allow: GET, PUT');
            reply(405, ['error' => 'Metode tidak didukung.']);
    }
} catch (RuleError $e) {
    reply(422, ['error' => $e->getMessage()]);
} catch (ConflictError $e) {
    reply(409, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log((string) $e);
    reply(500, ['error' => 'Server atau database bermasalah. Data belum tersimpan.']);
}
