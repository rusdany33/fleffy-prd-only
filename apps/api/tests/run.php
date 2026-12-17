<?php
declare(strict_types=1);

/**
 * Tes API tanpa dependensi: php apps/api/tests/run.php
 * Memakai database sementara `fleffy_prd_only_test` yang dibuat dan dihapus oleh tes ini.
 */
const TEST_DB = 'fleffy_prd_only_test';
putenv('DB_NAME=information_schema');
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/Rules.php';
require __DIR__ . '/../src/Repository.php';
set_error_handler(fn($no, $msg, $file, $line) => throw new ErrorException($msg, 0, $no, $file, $line));

$root = connect();
$root->exec('DROP DATABASE IF EXISTS ' . TEST_DB);
$sql = preg_replace('/--.*$/m', '', file_get_contents(__DIR__ . '/../../../database/schema.sql'));
foreach (array_filter(array_map('trim', explode(';', str_replace('fleffy_prd_only', TEST_DB, $sql)))) as $stmt) $root->exec($stmt);
putenv('DB_NAME=' . TEST_DB);
$repo = new Repository(connect());

$failed = 0;
function test(string $name, callable $fn): void
{
    global $failed;
    try { $fn(); echo "  lulus  $name\n"; } catch (Throwable $e) { $failed++; echo "  GAGAL  $name: {$e->getMessage()}\n"; }
}
function ok(bool $cond, string $msg): void { if (!$cond) throw new RuntimeException($msg); }
function rejects(string $class, callable $fn): void
{
    try { $fn(); } catch (Throwable $e) { ok($e instanceof $class, get_class($e) . ': ' . $e->getMessage()); return; }
    throw new RuntimeException("seharusnya ditolak dengan $class");
}

const T = '2026-12-17T01:02:03.456Z';
$order = [
    'id' => 'o1', 'code' => 'FLF-261217-001', 'customerName' => 'Contoh', 'whatsapp' => '', 'service' => 'Repaint', 'pairs' => 1,
    'amount' => 150000, 'method' => 'transfer', 'note' => '', 'createdAt' => T, 'updatedAt' => T, 'paymentRecordedAt' => T,
    'proof' => ['amount' => 150000, 'transferAt' => T, 'sender' => 'CONTOH', 'note' => ''],
    'requests' => [], 'decisions' => [], 'history' => [['at' => T, 'by' => 'Ari', 'text' => 'Pesanan dibuat.']],
];
$data = fn(array ...$orders) => ['version' => 1, 'counter' => count($orders), 'orders' => $orders, 'settings' => [
    'names' => ['admin' => 'Ari', 'owner' => 'Pak Bayu', 'finance' => 'Sinta'], 'procedure' => ['Langkah 1'],
    'contacts' => [['verifier' => 'owner', 'name' => 'Pak Bayu', 'phone' => '0812', 'note' => '']],
]];
$request = ['id' => 'r1', 'verifier' => 'owner', 'requestedAt' => T, 'requestedBy' => 'Ari', 'superseded' => false,
    'snapshot' => ['code' => 'FLF-261217-001', 'customerName' => 'Contoh', 'amount' => 150000]];
$result = fn(string $outcome, string $by = 'owner', string $note = '') => ['outcome' => $outcome, 'by' => $by, 'byName' => 'Pak Bayu', 'at' => T, 'note' => $note];
$forward = ['id' => 'd1', 'type' => 'teruskan', 'reason' => '', 'by' => 'Ari', 'at' => T, 'requestId' => 'r1'];

$rev = 0;
$waiting = ['requests' => [$request]] + $order;
$approved = ['requests' => [$request + ['result' => $result('sesuai')]]] + $order;

test('database kosong', fn() => ok($repo->load() === ['revision' => 0, 'data' => null], 'harus kosong'));
test('pesanan tersimpan utuh', function () use ($repo, $data, $order, &$rev) {
    $rev = $repo->save($data($order), $rev, false);
    ok(Rules::same($repo->load()['data'], $data($order)), 'data yang dibaca berbeda dari yang disimpan');
});
test('revisi lama ditolak', fn() => rejects(ConflictError::class, fn() => $repo->save($data($order), 0, false)));
test('pesanan tidak bisa dihapus', fn() => rejects(RuleError::class, fn() => $repo->save($data(), $rev, false)));
test('nominal 0 ditolak', fn() => rejects(RuleError::class, fn() => $repo->save($data(['amount' => 0] + $order), $rev, false)));
test('Teruskan tanpa pemeriksaan ditolak (V4)', fn() => rejects(RuleError::class, fn() => $repo->save($data(['decisions' => [$forward]] + $order), $rev, false)));
test('permintaan tersimpan (V5)', function () use ($repo, $data, $waiting, &$rev) { $rev = $repo->save($data($waiting), $rev, false); });
test('dua permintaan aktif ditolak', fn() => rejects(RuleError::class, fn() => $repo->save($data(['requests' => [$request, ['id' => 'r2'] + $request]] + $order), $rev, false)));
test('permintaan ulang saat menunggu ditolak', fn() => rejects(RuleError::class, fn() => $repo->save($data(['requests' => [['superseded' => true] + $request, ['id' => 'r2'] + $request]] + $order), $rev, false)));
test('Teruskan saat menunggu ditolak (V4)', fn() => rejects(RuleError::class, fn() => $repo->save($data(['decisions' => [$forward]] + $waiting), $rev, false)));
test('hasil dari Admin ditolak', fn() => rejects(RuleError::class, fn() => $repo->save($data(['requests' => [$request + ['result' => $result('sesuai', 'admin')]]] + $order), $rev, false)));
test('Tidak sesuai tanpa catatan ditolak', fn() => rejects(RuleError::class, fn() => $repo->save($data(['requests' => [$request + ['result' => $result('tidak_sesuai')]]] + $order), $rev, false)));
test('nominal berubah saat permintaan aktif ditolak', fn() => rejects(RuleError::class, fn() => $repo->save($data(['amount' => 200000] + $waiting), $rev, false)));
test('hasil Sesuai tersimpan (V6)', function () use ($repo, $data, $approved, &$rev) { $rev = $repo->save($data($approved), $rev, false); });
test('hasil tidak bisa diubah', fn() => rejects(RuleError::class, fn() => $repo->save($data(['requests' => [$request + ['result' => $result('tidak_sesuai', 'owner', 'x')]]] + $order), $rev, false)));
test('riwayat tidak bisa diubah', fn() => rejects(RuleError::class, fn() => $repo->save($data(['history' => []] + $approved), $rev, false)));
test('Teruskan setelah Sesuai tersimpan (V3)', function () use ($repo, $data, $approved, $forward, &$rev) {
    $final = ['decisions' => [$forward]] + $approved;
    $rev = $repo->save($data($final), $rev, false);
    ok(Rules::same($repo->load()['data'], $data($final)), 'data yang dibaca berbeda dari yang disimpan');
});
test('penolakan tidak menyisakan data', function () use ($repo, $rev) { ok($repo->load()['revision'] === $rev, 'revisi berubah'); });
test('muat ulang data contoh', function () use ($repo, $data, $order, &$rev) {
    $rev = $repo->save($data($order), $rev, true);
    ok($repo->load()['data']['orders'][0]['requests'] === [], 'data lama masih ada');
});

$root->exec('DROP DATABASE ' . TEST_DB);
echo $failed ? "\n$failed tes gagal\n" : "\nSemua tes lulus\n";
exit($failed ? 1 : 0);
