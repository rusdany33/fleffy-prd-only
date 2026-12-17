<?php
declare(strict_types=1);

final class ConflictError extends RuntimeException {}

/** Membaca dan menyimpan data di MySQL. Bentuk datanya sama dengan AppData di apps/web/src/types.ts. */
final class Repository
{
    public function __construct(private PDO $db) {}

    /** @return array{revision:int,data:?array} data bernilai null bila database masih kosong */
    public function load(bool $lock = false): array
    {
        $s = $this->all('SELECT * FROM app_settings WHERE id = 1' . ($lock ? ' FOR UPDATE' : ''))[0] ?? null;
        if (!$s) return ['revision' => 0, 'data' => null];

        $proofs = array_column($this->all('SELECT * FROM payment_proofs'), null, 'order_id');
        $results = array_column($this->all('SELECT * FROM verification_results'), null, 'request_id');
        $requests = $decisions = $history = [];
        foreach ($this->all('SELECT * FROM verification_requests ORDER BY order_id, position') as $r) {
            $x = [
                'id' => $r['id'], 'verifier' => $r['verifier'], 'requestedAt' => self::iso($r['requested_at']),
                'requestedBy' => $r['requested_by'], 'superseded' => (bool) $r['superseded'],
                'snapshot' => ['code' => $r['snapshot_code'], 'customerName' => $r['snapshot_customer_name'], 'amount' => self::num($r['snapshot_amount'])],
            ];
            if ($v = $results[$r['id']] ?? null) {
                $x['result'] = ['outcome' => $v['outcome'], 'by' => $v['by_role'], 'byName' => $v['by_name'], 'at' => self::iso($v['submitted_at']), 'note' => $v['note']];
            }
            $requests[$r['order_id']][] = $x;
        }
        foreach ($this->all('SELECT * FROM decisions ORDER BY order_id, position') as $d) {
            $x = ['id' => $d['id'], 'type' => $d['type'], 'reason' => $d['reason'], 'by' => $d['decided_by'], 'at' => self::iso($d['decided_at'])];
            if ($d['request_id'] !== null) $x['requestId'] = $d['request_id'];
            $decisions[$d['order_id']][] = $x;
        }
        foreach ($this->all('SELECT * FROM order_history ORDER BY order_id, position') as $h) {
            $history[$h['order_id']][] = ['at' => self::iso($h['happened_at']), 'by' => $h['actor'], 'text' => $h['description']];
        }

        $orders = [];
        foreach ($this->all('SELECT * FROM orders ORDER BY position') as $o) {
            $x = [
                'id' => $o['id'], 'code' => $o['code'], 'customerName' => $o['customer_name'], 'whatsapp' => $o['whatsapp'],
                'service' => $o['service'], 'pairs' => (int) $o['pairs'], 'amount' => self::num($o['amount']), 'method' => $o['method'],
                'note' => $o['note'], 'createdAt' => self::iso($o['created_at']), 'updatedAt' => self::iso($o['updated_at']),
                'requests' => $requests[$o['id']] ?? [], 'decisions' => $decisions[$o['id']] ?? [], 'history' => $history[$o['id']] ?? [],
            ];
            if ($o['payment_recorded_at'] !== null) $x['paymentRecordedAt'] = self::iso($o['payment_recorded_at']);
            if ($o['is_sample']) $x['sample'] = true;
            if ($p = $proofs[$o['id']] ?? null) {
                $x['proof'] = ['amount' => self::num($p['amount']), 'transferAt' => self::iso($p['transfer_at']), 'sender' => $p['sender'], 'note' => $p['note']];
            }
            $orders[] = $x;
        }
        return ['revision' => (int) $s['revision'], 'data' => [
            'version' => 1, 'orders' => $orders, 'counter' => (int) $s['order_counter'],
            'settings' => [
                'names' => json_decode($s['staff_names'], true),
                'contacts' => $this->all('SELECT verifier, name, phone, note FROM verifier_contacts ORDER BY verifier'),
                'procedure' => json_decode($s['procedure_steps'], true),
            ],
        ]];
    }

    /** Menyimpan perubahan dalam satu transaksi. $reset mengganti semua pesanan dengan data contoh. */
    public function save(array $data, int $revision, bool $reset): int
    {
        $this->db->beginTransaction();
        try {
            $current = $this->load(true);
            if ($current['revision'] !== $revision) {
                throw new ConflictError('Data sudah diubah dari perangkat lain. Data terbaru dimuat, ulangi perubahan Anda.');
            }
            if ($reset) {
                $this->run('DELETE FROM orders');
                $current['data'] = null;
            }
            $old = array_column($current['data']['orders'] ?? [], null, 'id');
            $new = array_column($data['orders'], null, 'id');
            if (count($new) !== count($data['orders']) || array_diff_key($old, $new)) throw new RuleError('Pesanan tidak dapat dihapus.');

            foreach ($data['orders'] as $i => $o) {
                $before = $old[$o['id']] ?? null;
                if (Rules::same($before, $o)) continue;
                Rules::check($before, $o);
                $this->saveOrder($o, $i);
            }
            $s = $data['settings'];
            $this->run(
                'INSERT INTO app_settings (id, revision, order_counter, staff_names, procedure_steps) VALUES (1,?,?,?,?)
                 ON DUPLICATE KEY UPDATE revision=VALUES(revision), order_counter=VALUES(order_counter), staff_names=VALUES(staff_names), procedure_steps=VALUES(procedure_steps)',
                [$revision + 1, $data['counter'], self::json($s['names']), self::json($s['procedure'])]);
            foreach ($s['contacts'] as $c) {
                $this->run('REPLACE INTO verifier_contacts (verifier, name, phone, note) VALUES (?,?,?,?)', [$c['verifier'], $c['name'], $c['phone'], $c['note']]);
            }
            $this->db->commit();
            return $revision + 1;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function saveOrder(array $o, int $position): void
    {
        $this->run(
            'INSERT INTO orders (id, position, code, customer_name, whatsapp, service, pairs, amount, method, note, payment_recorded_at, is_sample, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE customer_name=VALUES(customer_name), whatsapp=VALUES(whatsapp), service=VALUES(service), pairs=VALUES(pairs), amount=VALUES(amount),
               method=VALUES(method), note=VALUES(note), payment_recorded_at=VALUES(payment_recorded_at), updated_at=VALUES(updated_at)',
            [$o['id'], $position, $o['code'], $o['customerName'], $o['whatsapp'], $o['service'], $o['pairs'], $o['amount'], $o['method'], $o['note'],
             isset($o['paymentRecordedAt']) ? self::sql($o['paymentRecordedAt']) : null, (int) ($o['sample'] ?? false), self::sql($o['createdAt']), self::sql($o['updatedAt'])]);

        $this->run('DELETE FROM payment_proofs WHERE order_id = ?', [$o['id']]);
        if ($p = $o['proof'] ?? null) {
            $this->run('INSERT INTO payment_proofs (order_id, amount, transfer_at, sender, note) VALUES (?,?,?,?,?)',
                [$o['id'], $p['amount'], self::sql($p['transferAt']), $p['sender'], $p['note']]);
        }
        // Baris lama tidak ditimpa: Rules sudah memastikan isinya tidak berubah.
        foreach ($o['requests'] as $i => $r) {
            $this->run(
                'INSERT INTO verification_requests (id, order_id, position, verifier, requested_at, requested_by, superseded, snapshot_code, snapshot_customer_name, snapshot_amount)
                 VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE superseded = VALUES(superseded)',
                [$r['id'], $o['id'], $i, $r['verifier'], self::sql($r['requestedAt']), $r['requestedBy'], (int) $r['superseded'],
                 $r['snapshot']['code'], $r['snapshot']['customerName'], $r['snapshot']['amount']]);
            if ($v = $r['result'] ?? null) {
                $this->run(
                    'INSERT INTO verification_results (request_id, outcome, by_role, by_name, submitted_at, note) VALUES (?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE request_id = VALUES(request_id)',
                    [$r['id'], $v['outcome'], $v['by'], $v['byName'], self::sql($v['at']), $v['note']]);
            }
        }
        foreach ($o['decisions'] as $i => $d) {
            $this->run(
                'INSERT INTO decisions (id, order_id, position, type, reason, decided_by, decided_at, request_id) VALUES (?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE id = VALUES(id)',
                [$d['id'], $o['id'], $i, $d['type'], $d['reason'], $d['by'], self::sql($d['at']), $d['requestId'] ?? null]);
        }
        foreach ($o['history'] as $i => $h) {
            $this->run(
                'INSERT INTO order_history (order_id, position, happened_at, actor, description) VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE position = VALUES(position)',
                [$o['id'], $i, self::sql($h['at']), $h['by'], $h['text']]);
        }
    }

    private function all(string $sql): array
    {
        return $this->db->query($sql)->fetchAll();
    }

    private function run(string $sql, array $args = []): void
    {
        $this->db->prepare($sql)->execute($args);
    }

    private static function json(array $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function num(string $v): int|float
    {
        $f = (float) $v;
        return floor($f) === $f ? (int) $f : $f;
    }

    private static function iso(string $v): string
    {
        return (new DateTimeImmutable($v, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function sql(string $v): string
    {
        return (new DateTimeImmutable($v))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
