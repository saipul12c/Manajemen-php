<?php
/**
 * Generator perintah printer thermal ESC/POS (lebar 32 karakter, 58mm).
 *
 * Struk dihasilkan sebagai payload mentah yang dapat dikirim ke printer
 * thermal (Bluetooth/USB/LAN) melalui aplikasi jembatan cetak di perangkat
 * kasir. Ini bukan driver printer, melainkan format data standar ESC/POS.
 */

if (!function_exists('escposInit')) {
    function escposInit(): string { return "\x1B\x40"; }
}
if (!function_exists('escposAlign')) {
    function escposAlign(string $align): string {
        $code = match ($align) { 'center' => 1, 'right' => 2, default => 0 };
        return "\x1B\x61" . chr($code);
    }
}
if (!function_exists('escposBold')) {
    function escposBold(bool $on): string { return "\x1B\x45" . ($on ? "\x01" : "\x00"); }
}
if (!function_exists('escposCut')) {
    function escposCut(): string { return "\x1D\x56\x41\x03"; }
}
if (!function_exists('escposRupiah')) {
    function escposRupiah(float $amount): string {
        return number_format($amount, 0, ',', '.');
    }
}

if (!function_exists('buildKantinReceiptEscpos')) {
    /**
     * @param array $order  Baris kantin_orders + student_name/nisn/officer_name
     * @param array $items  Item dari items_json
     * @param bool  $isVoid Tandai struk sebagai transaksi yang dibatalkan
     */
    function buildKantinReceiptEscpos(array $order, array $items, string $schoolName, bool $isVoid = false): string {
        $line = str_repeat('-', 32);
        $out = escposInit()
            . escposAlign('center') . escposBold(true)
            . mb_substr($schoolName, 0, 32) . "\n"
            . escposBold(false) . "KANTIN & KOPERASI CASHLESS\n"
            . (string)($order['order_code'] ?? '') . "\n"
            . (string)($order['created_at'] ?? date('Y-m-d H:i:s')) . "\n"
            . ($isVoid ? escposBold(true) . "*** DIBATALKAN ***\n" . escposBold(false) : '')
            . escposAlign('left') . $line . "\n";

        $nisnText = trim((string)($order['nisn'] ?? ''));
        $out .= 'Siswa : ' . mb_substr((string)($order['student_name'] ?? '-'), 0, 23) . "\n"
            . 'NISN  : ' . ($nisnText !== '' ? $nisnText : '-') . "\n"
            . 'Kasir : ' . mb_substr((string)($order['officer_name'] ?? '-'), 0, 23) . "\n"
            . 'Bayar : ' . (($order['payment_method'] ?? '') === 'cashless_savings' ? 'Cashless Tabungan' : 'Tunai') . "\n"
            . $line . "\n";

        foreach ($items as $item) {
            $name = mb_substr((string)($item['name'] ?? 'Item'), 0, 20);
            $qty = max(1, (int)($item['qty'] ?? 1));
            $price = (float)($item['price'] ?? 0);
            $subtotal = (float)($item['subtotal'] ?? ($price * $qty));
            $out .= $name . "\n"
                . '  ' . $qty . ' x ' . escposRupiah($price)
                . str_pad(escposRupiah($subtotal), 32 - (6 + strlen((string)$qty) + strlen(escposRupiah($price))), ' ', STR_PAD_LEFT) . "\n";
        }

        $out .= $line . "\n"
            . escposBold(true) . 'TOTAL' . str_pad(escposRupiah((float)($order['total_amount'] ?? 0)), 27, ' ', STR_PAD_LEFT) . escposBold(false) . "\n"
            . escposAlign('center') . "Terima kasih telah bertransaksi!\n"
            . "Simpan struk ini sebagai bukti.\n\n\n\n"
            . escposCut();
        return $out;
    }
}
