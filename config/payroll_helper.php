<?php
/**
 * Helper kalkulasi potongan payroll: BPJS Ketenagakerjaan/Kesehatan (bagian pegawai)
 * dan estimasi PPh 21 metode tahunan (Pasal 17 UU HPP).
 *
 * Catatan: hasil PPh 21 adalah estimasi tahunan yang dibagi 12. Status PTKP
 * memakai nilai setting pph21_ptkp_tahunan (default TK/0 = Rp54.000.000).
 * Ini bukan pengganti perhitungan final oleh konsultan pajak.
 */

if (!function_exists('calculatePayrollDeductions')) {
    /**
     * @param float $grossMonthly Gaji bruto sebulan (gaji pokok + tunjangan + honor)
     * @param array $settings     getSetting()/getSchoolSettings() dengan kunci:
     *                            bpjs_health_pct (default 1), bpjs_jht_pct (default 2),
     *                            bpjs_jp_pct (default 1), pph21_enabled ('1'/'0', default '1'),
     *                            pph21_ptkp_tahunan (default 54000000)
     * @return array{bpjs_health:float,bpjs_jht:float,bpjs_jp:float,pph21:float,total:float}
     */
    function calculatePayrollDeductions(float $grossMonthly, array $settings = []): array {
        $pct = static function (string $key, float $default) use ($settings): float {
            $value = isset($settings[$key]) && is_numeric($settings[$key]) ? (float)$settings[$key] : $default;
            return max(0.0, min(100.0, $value));
        };

        $bpjsHealth = round($grossMonthly * $pct('bpjs_health_pct', 1.0) / 100, 2);
        $bpjsJht = round($grossMonthly * $pct('bpjs_jht_pct', 2.0) / 100, 2);
        $bpjsJp = round($grossMonthly * $pct('bpjs_jp_pct', 1.0) / 100, 2);
        $employeeBpjsTotal = $bpjsHealth + $bpjsJht + $bpjsJp;

        $pph21Monthly = 0.0;
        $pphEnabled = !isset($settings['pph21_enabled']) || (string)$settings['pph21_enabled'] === '1';
        if ($pphEnabled && $grossMonthly > 0) {
            $annualGross = max(0.0, ($grossMonthly - $employeeBpjsTotal) * 12);
            $ptkp = isset($settings['pph21_ptkp_tahunan']) && is_numeric($settings['pph21_ptkp_tahunan'])
                ? max(0.0, (float)$settings['pph21_ptkp_tahunan'])
                : 54000000.0;
            $taxable = max(0.0, $annualGross - $ptkp);

            // Tarif progresif Pasal 17 UU HPP.
            $brackets = [
                [60000000.0, 0.05],
                [250000000.0, 0.15],
                [500000000.0, 0.25],
                [5000000000.0, 0.30],
                [INF, 0.35],
            ];
            $annualTax = 0.0;
            $lower = 0.0;
            foreach ($brackets as [$upper, $rate]) {
                if ($taxable <= $lower) {
                    break;
                }
                $annualTax += (min($taxable, $upper) - $lower) * $rate;
                $lower = $upper;
            }
            $pph21Monthly = round($annualTax / 12, 2);
        }

        return [
            'bpjs_health' => $bpjsHealth,
            'bpjs_jht' => $bpjsJht,
            'bpjs_jp' => $bpjsJp,
            'pph21' => $pph21Monthly,
            'total' => round($employeeBpjsTotal + $pph21Monthly, 2),
        ];
    }
}
