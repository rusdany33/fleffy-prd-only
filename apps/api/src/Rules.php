<?php
declare(strict_types=1);

final class RuleError extends RuntimeException {}

/**
 * Aturan bisnis PRD yang dicek ulang di server sebelum data disimpan,
 * sehingga tidak bisa dilewati dengan mengirim permintaan langsung ke API.
 */
final class Rules
{
    /** @param array|null $old pesanan yang tersimpan, atau null bila pesanan baru */
    public static function check(?array $old, array $new): void
    {
        self::order($new);
        if ($old !== null) self::appendOnly($old, $new);

        $active = array_values(array_filter($new['requests'], fn($r) => !$r['superseded']));
        if (count($active) > 1) throw new RuleError('Satu pesanan hanya boleh memiliki satu permintaan aktif.');
        $active = $active[0] ?? null;

        $oldRequests = array_column($old['requests'] ?? [], null, 'id');
        // Aturan bisnis 4: permintaan ulang hanya setelah hasil Tidak sesuai atau Perlu klarifikasi.
        if (count($new['requests']) > count($oldRequests)) {
            foreach ($oldRequests as $r) {
                if (!$r['superseded'] && in_array($r['result']['outcome'] ?? null, [null, 'sesuai'], true)) {
                    throw new RuleError('Permintaan ulang hanya dapat dibuat setelah hasil Tidak sesuai atau Perlu klarifikasi.');
                }
            }
        }
        foreach ($new['requests'] as $r) {
            $before = $oldRequests[$r['id']] ?? null;
            if ($before === null && ($new['method'] !== 'transfer' || empty($new['paymentRecordedAt']))) {
                throw new RuleError('Pemeriksaan hanya untuk pembayaran Bank Transfer yang sudah dicatat.');
            }
            if (isset($r['result']) && !isset($before['result'])) self::result($new, $r);
        }
        // Aturan bisnis 9: permintaan aktif harus sesuai dengan nominal pesanan terbaru.
        if ($active !== null && (float) $active['snapshot']['amount'] !== (float) $new['amount']) {
            throw new RuleError('Nominal berubah. Permintaan pemeriksaan perlu dikirim ulang.');
        }
        foreach (array_slice($new['decisions'], count($old['decisions'] ?? [])) as $d) self::decision($new, $active, $d);
    }

    /** Perbandingan ketat yang mengabaikan urutan kunci. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::sorted($a) === self::sorted($b);
    }

    private static function sorted(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        ksort($v);
        return array_map(self::sorted(...), $v);
    }

    private static function order(array $o): void
    {
        if (trim($o['customerName']) === '' || trim($o['service']) === '') throw new RuleError('Pelanggan dan layanan wajib diisi.');
        if (!is_numeric($o['amount']) || $o['amount'] <= 0) throw new RuleError('Nominal tagihan harus lebih dari 0.');
        if (!is_int($o['pairs']) || $o['pairs'] < 1) throw new RuleError('Jumlah pasang minimal 1.');
        if (!in_array($o['method'], ['tunai', 'transfer'], true)) throw new RuleError('Metode pembayaran tidak valid.');
    }

    private static function result(array $o, array $r): void
    {
        $res = $r['result'];
        if (!in_array($res['by'], ['owner', 'finance'], true)) throw new RuleError('Hanya Pemeriksa (Owner/Finance) yang dapat memasukkan hasil pemeriksaan.');
        if ($res['outcome'] !== 'sesuai' && trim($res['note']) === '') throw new RuleError('Catatan wajib diisi untuk hasil Tidak sesuai atau Perlu klarifikasi.');
        if ($r['snapshot']['code'] !== $o['code']) throw new RuleError('Hasil harus merujuk pesanan yang sama dengan permintaannya.');
    }

    private static function decision(array $o, ?array $active, array $d): void
    {
        if ($d['type'] === 'tahan') {
            if (trim($d['reason']) === '') throw new RuleError('Alasan menahan pesanan wajib diisi.');
            return;
        }
        if ($o['method'] === 'tunai') return;
        if (($active['result']['outcome'] ?? null) !== 'sesuai' || ($d['requestId'] ?? null) !== $active['id']) {
            throw new RuleError('Pesanan hanya dapat diteruskan jika hasil pemeriksaan terakhir Sesuai.');
        }
    }

    /** NFR-04: permintaan, hasil, keputusan, dan riwayat tidak dapat dihapus atau diubah diam-diam. */
    private static function appendOnly(array $old, array $new): void
    {
        $fail = fn() => throw new RuleError('Riwayat, hasil, dan keputusan yang tersimpan tidak dapat diubah atau dihapus.');
        if ($old['code'] !== $new['code']) $fail();
        foreach (['decisions', 'history'] as $k) {
            foreach ($old[$k] as $i => $row) if (!self::same($new[$k][$i] ?? null, $row)) $fail();
        }
        foreach ($old['requests'] as $i => $r) {
            $n = $new['requests'][$i] ?? null;
            if ($n === null || ($r['superseded'] && !$n['superseded'])) $fail();
            if (isset($r['result']) && !self::same($n['result'] ?? null, $r['result'])) $fail();
            unset($r['superseded'], $n['superseded'], $r['result'], $n['result']);
            if (!self::same($r, $n)) $fail();
        }
    }
}
