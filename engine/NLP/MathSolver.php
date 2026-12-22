<?php

namespace Sentinel\NLP;

class MathSolver
{
    /**
     * Cek apakah pesan adalah pertanyaan matematika, kalkulasi, waktu, atau konversi
     */
    public static function isMathQuery(string $text): bool
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');

        // Pertanyaan waktu / tanggal
        if (preg_match('/\b(jam berapa|pukul berapa|hari apa|tanggal berapa|sekarang jam|waktu sekarang|what time|what day|what date)\b/i', $lower)) {
            return true;
        }

        // Kata kunci matematika eksplisit
        if (preg_match('/\b(hitung|kalkulasi|berapa hasil|berapakah hasil|hasil dari|akar dari|pangkat|persen|diskon|keliling|luas|kalikan|tambahkan|kurangi|kurangkan|bagikan|calculate|compute|square root|percent|discount|area|perimeter|multiply|subtract|divide|plus|minus|times)\b/i', $lower)) {
            return true;
        }

        // Pola ekspresi matematika angka dan operator, misalnya "25 * 4 + 10", "150 / 3", "(10 + 20) * 5"
        if (preg_match('/^[\d\s\+\-\*\/\^\(\)\.\,\%]+$/', $lower) && preg_match('/[\+\-\*\/\^]/', $lower)) {
            return true;
        }

        // Pola "X + Y", "X * Y", "X / Y" dalam kalimat
        if (preg_match('/\d+\s*[\+\-\*\/xX\^]\s*\d+/', $lower)) {
            return true;
        }

        return false;
    }

    /**
     * Selesaikan pertanyaan matematika atau waktu dan kembalikan jawaban terstruktur
     */
    public static function solve(string $text, ?string $lang = null): ?array
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');

        // 1. Cek pertanyaan waktu & tanggal
        $timeResult = self::solveTimeQuery($lower, $lang);
        if ($timeResult !== null) {
            return $timeResult;
        }

        // 2. Cek pertanyaan persentase
        $percentResult = self::solvePercentage($lower, $lang);
        if ($percentResult !== null) {
            return $percentResult;
        }

        // 3. Cek geometri sederhana (luas / keliling)
        $geomResult = self::solveGeometry($lower, $lang);
        if ($geomResult !== null) {
            return $geomResult;
        }

        // 4. Cek ekspresi aritmatika
        $arithResult = self::solveArithmetic($lower, $lang);
        if ($arithResult !== null) {
            return $arithResult;
        }

        return null;
    }

    /**
     * Selesaikan pertanyaan terkait jam dan kalender
     */
    protected static function solveTimeQuery(string $text, ?string $lang = null): ?array
    {
        date_default_timezone_set('Asia/Jakarta');
        $lang = $lang ?? detectTextLanguage($text) ?? getCurrentLang();

        $currentDay = i18nDayNames($lang)[date('l')] ?? date('l');
        $currentMonth = i18nMonthNames($lang)[(int)date('n')] ?? date('F');
        $currentDate = date('j') . ' ' . $currentMonth . ' ' . date('Y');
        $currentTime = date('H:i:s') . ' WIB';

        if (preg_match('/\b(jam berapa|pukul berapa|sekarang jam|waktu sekarang|what time)\b/i', $text)) {
            return [
                'thought' => "Pengguna menanyakan waktu saat ini. Sistem membaca waktu sistem lokal (WIB).",
                'reply'   => __tfLang('ai.engine.math.time', ['time' => $currentTime], $lang),
                'type'    => 'time_query'
            ];
        }

        if (preg_match('/\b(hari apa|hari ini apa|what day)\b/i', $text)) {
            return [
                'thought' => "Pengguna menanyakan nama hari saat ini.",
                'reply'   => __tfLang('ai.engine.math.day', ['day' => $currentDay, 'date' => $currentDate], $lang),
                'type'    => 'day_query'
            ];
        }

        if (preg_match('/\b(tanggal berapa|hari ini tanggal|sekarang tanggal|what date|what is the date)\b/i', $text)) {
            return [
                'thought' => "Pengguna menanyakan tanggal hari ini.",
                'reply'   => __tfLang('ai.engine.math.date', ['date' => $currentDate, 'day' => $currentDay], $lang),
                'type'    => 'date_query'
            ];
        }

        return null;
    }

    /**
     * Normalisasi string angka lokal Indonesia/Inggris menjadi float
     */
    protected static function parseLocalizedNumber(string $raw): float
    {
        $s = trim($raw);
        if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
            // 1.250.000,50 -> 1250000.50 (atau 1,250.50 -> 1250.50)
            if (strrpos($s, ',') > strrpos($s, '.')) {
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif (strpos($s, ',') !== false) {
            // 1,5 -> 1.5; 250,000 -> 250000 jika tepat 3 digit di belakang koma dan bukan desimal kecil? Anggap koma tunggal sebagai desimal kecuali multi-koma
            if (substr_count($s, ',') > 1) {
                $s = str_replace(',', '', $s);
            } else {
                $s = str_replace(',', '.', $s);
            }
        } elseif (substr_count($s, '.') > 1 || preg_match('/^\d{1,3}(?:\.\d{3})+$/', $s)) {
            // 250.000 atau 1.500.000 -> pemisah ribuan Indonesia
            $s = str_replace('.', '', $s);
        }
        return (float)$s;
    }

    /**
     * Hitung persentase: "diskon 20% dari 500000" atau "15% dari 250000"
     */
    protected static function solvePercentage(string $text, ?string $lang = null): ?array
    {
        $lang = $lang ?? detectTextLanguage($text) ?? getCurrentLang();
        // Prioritaskan pola diskon terlebih dahulu agar tidak tertangkap pola persentase umum
        if (preg_match('/(?:diskon|discount)\s*(\d+(?:[\.,]\d+)?)\s*(?:%|persen|percent)\s*(?:dari|of)\s*(?:rp\.?\s*)?([\d\.,]+)/i', $text, $matches)) {
            $discount = (float)str_replace(',', '.', $matches[1]);
            $price = self::parseLocalizedNumber($matches[2]);

            if ($price > 0) {
                $discountAmount = ($discount / 100) * $price;
                $finalPrice = $price - $discountAmount;

                return [
                    'thought' => "Menghitung diskon {$discount}% dari Rp " . number_format($price, 0, ',', '.') . ". Potongan = {$discountAmount}, Total bayar = {$finalPrice}.",
                    'reply'   => __tfLang('ai.engine.math.discount', [
                        'price' => number_format($price, 0, ',', '.'),
                        'discount' => $discount,
                        'amount' => number_format($discountAmount, 0, ',', '.'),
                        'final' => number_format($finalPrice, 0, ',', '.'),
                    ], $lang),
                    'type'    => 'discount'
                ];
            }
        }

        // Misal: "15% dari 250000" atau "15 persen dari 250.000"
        if (preg_match('/(\d+(?:[\.,]\d+)?)\s*(?:%|persen|percent)\s*(?:dari|of)\s*(?:rp\.?\s*)?([\d\.,]+)/i', $text, $matches)) {
            $p = (float)str_replace(',', '.', $matches[1]);
            $base = self::parseLocalizedNumber($matches[2]);

            if ($base > 0) {
                $result = ($p / 100) * $base;
                $formattedResult = number_format($result, 2, ',', '.');
                $formattedBase = number_format($base, 2, ',', '.');
                $formattedBase = rtrim(rtrim($formattedBase, '0'), ',');

                return [
                    'thought' => "Menghitung persentase: {$p}% dari {$formattedBase}. Rumus: ({$p} / 100) * {$base} = {$result}.",
                    'reply'   => __tfLang('ai.engine.math.percentage', [
                        'percent' => $p,
                        'base' => $formattedBase,
                        'result' => $formattedResult,
                    ], $lang),
                    'type'    => 'percentage'
                ];
            }
        }

        return null;
    }

    /**
     * Hitung geometri dasar: luas lingkaran, segitiga, persegi panjang
     */
    protected static function solveGeometry(string $text, ?string $lang = null): ?array
    {
        $lang = $lang ?? detectTextLanguage($text) ?? getCurrentLang();
        // Luas lingkaran r = ...
        if (preg_match('/(?:luas\s+lingkaran|area\s+of\s+(?:a\s+)?circle).*?(?:r|jari[\s\-]*jari|radius)\s*(?:=|adalah|is)?\s*(\d+(?:[\.,]\d+)?)/i', $text, $m)) {
            $r = (float)str_replace(',', '.', $m[1]);
            $area = pi() * ($r ** 2);
            $formatted = number_format($area, 2, ',', '.');
            return [
                'thought' => "Menghitung luas lingkaran dengan jari-jari r = {$r}. Rumus: π × r².",
                'reply'   => __tfLang('ai.engine.math.circle_area', ['radius' => $r, 'area' => $formatted], $lang),
                'type'    => 'geometry'
            ];
        }

        // Luas segitiga alas ... tinggi ...
        if (preg_match('/(?:luas\s+segitiga|area\s+of\s+(?:a\s+)?triangle).*?(?:alas|base)\s*(?:=|adalah|is)?\s*(\d+(?:[\.,]\d+)?).*?(?:tinggi|height)\s*(?:=|adalah|is)?\s*(\d+(?:[\.,]\d+)?)/i', $text, $m)) {
            $a = (float)str_replace(',', '.', $m[1]);
            $t = (float)str_replace(',', '.', $m[2]);
            $area = 0.5 * $a * $t;
            $formatted = number_format($area, 2, ',', '.');
            return [
                'thought' => "Menghitung luas segitiga: alas = {$a}, tinggi = {$t}. Rumus: 0.5 × a × t.",
                'reply'   => __tfLang('ai.engine.math.triangle_area', ['base' => $a, 'height' => $t, 'area' => $formatted], $lang),
                'type'    => 'geometry'
            ];
        }

        return null;
    }

    /**
     * Parser & Evaluator ekspresi matematika aman
     */
    protected static function solveArithmetic(string $text, ?string $lang = null): ?array
    {
        $lang = $lang ?? detectTextLanguage($text) ?? getCurrentLang();
        // Bersihkan teks untuk mengambil ekspresi matematika
        $expr = $text;

        // Hilangkan kata awalan seperti "hitung", "berapa hasil dari", "berapakah", "akar", dll
        $expr = preg_replace('/^(?:tolong\s+|please\s+)?(?:hitung|kalkulasi|berapa(?:kah)?\s+(?:hasil(?:nya)?)?(?:\s+dari)?|calculate|compute|what\s+is)\s*/iu', '', $expr);
        $expr = trim($expr, " ?.,;:\t\n\r\0\x0B");

        // Pola verbal: "kalikan A dengan B", "tambahkan A dengan B", "kurangi A dengan B", "bagi A dengan B"
        $expr = preg_replace('/\bkalikan\s+(\d+(?:[\.,]\d+)?)\s+(?:dengan\s+)?(\d+(?:[\.,]\d+)?)\b/ui', '$1 * $2', $expr);
        $expr = preg_replace('/\btambahkan\s+(\d+(?:[\.,]\d+)?)\s+(?:dengan|ke)?\s*(\d+(?:[\.,]\d+)?)\b/ui', '$1 + $2', $expr);
        $expr = preg_replace('/\bkurangi\s+(\d+(?:[\.,]\d+)?)\s+(?:dengan\s+)?(\d+(?:[\.,]\d+)?)\b/ui', '$1 - $2', $expr);
        $expr = preg_replace('/\bbagikan?\s+(\d+(?:[\.,]\d+)?)\s+(?:dengan\s+)?(\d+(?:[\.,]\d+)?)\b/ui', '$1 / $2', $expr);
        $expr = preg_replace('/\bmultiply\s+(\d+(?:[\.,]\d+)?)\s+(?:by\s+)?(\d+(?:[\.,]\d+)?)\b/ui', '$1 * $2', $expr);
        $expr = preg_replace('/\badd\s+(\d+(?:[\.,]\d+)?)\s+(?:and|to)?\s*(\d+(?:[\.,]\d+)?)\b/ui', '$1 + $2', $expr);
        $expr = preg_replace('/\bsubtract\s+(\d+(?:[\.,]\d+)?)\s+(?:from\s+)?(\d+(?:[\.,]\d+)?)\b/ui', '$2 - $1', $expr);
        $expr = preg_replace('/\bdivide\s+(\d+(?:[\.,]\d+)?)\s+(?:by\s+)?(\d+(?:[\.,]\d+)?)\b/ui', '$1 / $2', $expr);

        // Ganti kata-kata operator bahasa Indonesia / simbol
        $expr = preg_replace('/\b(?:kali|dikalikan|kalikan|multiply|times)\b/iu', '*', $expr);
        $expr = preg_replace('/\b(?:bagi|dibagi|bagikan|divide|divided\s+by)\b/iu', '/', $expr);
        $expr = preg_replace('/\b(?:tambah|ditambah|tambahkan|plus|add)\b/iu', '+', $expr);
        $expr = preg_replace('/\b(?:kurang|dikurangi|kurangi|kurangkan|minus|subtract)\b/iu', '-', $expr);
        $expr = preg_replace('/\b(?:dengan|by)\b/iu', ' ', $expr);
        $expr = preg_replace('/\b(?:pangkat|power)\b/iu', '^', $expr);
        $expr = preg_replace('/(?<=\d|\))\s*[xX]\s*(?=\d|\()/', '*', $expr); // 5 x 4 -> 5 * 4 tanpa merusak huruf x di dalam kata
        // Konversi koma desimal (misal 1,5 -> 1.5) sebelum sanitasi
        $expr = preg_replace('/(\d),(\d+)/', '$1.$2', $expr);

        // Deteksi "akar 81" atau "akar dari 81" atau "sqrt(81)"
        if (preg_match('/(?:akar|sqrt|square\s+root)(?:\s+dari|\s+of)?\s*(\d+(?:[\.,]\d+)?)/iu', $expr, $m)) {
            $val = (float)str_replace(',', '.', $m[1]);
            if ($val < 0) {
                return [
                    'thought' => "Mencoba menghitung akar kuadrat dari bilangan negatif.",
                    'reply'   => __tfLang('ai.engine.math.sqrt_negative', ['value' => $val, 'imaginary' => sqrt(abs($val))], $lang),
                    'type'    => 'math'
                ];
            }
            $ans = sqrt($val);
            return [
                'thought' => "Menghitung akar kuadrat dari {$val}: √{$val} = {$ans}.",
                'reply'   => __tfLang('ai.engine.math.sqrt', ['value' => $val, 'result' => round($ans, 6)], $lang),
                'type'    => 'math'
            ];
        }

        // Pastikan hanya karakter aman matematika yang tersisa: 0-9, +, -, *, /, ^, (, ), ., spasi
        $sanitized = preg_replace('/[^\d\+\-\*\/\^\(\)\.\s]/', '', $expr);
        $sanitized = trim($sanitized);

        if (empty($sanitized) || !preg_match('/[\+\-\*\/\^]/', $sanitized) || !preg_match('/\d/', $sanitized)) {
            return null;
        }

        // Evaluasi aman menggunakan parser infix / Shunting-yard algorithm
        try {
            $result = self::evaluateMathExpression($sanitized);
            if ($result === null || is_nan($result) || is_infinite($result)) {
                return null;
            }

            if (fmod($result, 1) !== 0.0) {
                $formattedResult = number_format($result, 4, ',', '.');
                $cleanResult = rtrim(rtrim($formattedResult, '0'), ',');
            } else {
                $cleanResult = number_format($result, 0, ',', '.');
            }

            return [
                'thought' => "Menemukan ekspresi aritmatika: `{$sanitized}`. Evaluasi hierarki operator (* / sebelum + -) menghasilkan {$result}.",
                'reply'   => __tfLang('ai.engine.math.arithmetic', ['expression' => $sanitized, 'result' => $cleanResult], $lang),
                'type'    => 'arithmetic'
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Evaluator ekspresi matematika murni tanpa eval()
     */
    protected static function evaluateMathExpression(string $expr): ?float
    {
        // Tokenisasi ekspresi
        $tokens = [];
        $length = strlen($expr);
        $numBuffer = '';

        for ($i = 0; $i < $length; $i++) {
            $ch = $expr[$i];

            if ($ch === ' ' || $ch === "\t") {
                if ($numBuffer !== '') {
                    $tokens[] = (float)$numBuffer;
                    $numBuffer = '';
                }
                continue;
            }

            if (ctype_digit($ch) || $ch === '.') {
                $numBuffer .= $ch;
            } else {
                if ($numBuffer !== '') {
                    $tokens[] = (float)$numBuffer;
                    $numBuffer = '';
                }

                if (in_array($ch, ['+', '-', '*', '/', '^', '(', ')'], true)) {
                    // Deteksi unary minus (misal "-5", "-(5+3)", "2 * -3") -> gunakan operator unary '~'
                    $prev = empty($tokens) ? null : end($tokens);
                    if ($ch === '-' && ($prev === null || $prev === '(' || in_array($prev, ['+', '-', '*', '/', '^', '~'], true))) {
                        $tokens[] = '~';
                        continue;
                    }
                    $tokens[] = $ch;
                }
            }
        }

        if ($numBuffer !== '') {
            $tokens[] = (float)$numBuffer;
        }

        if (empty($tokens)) {
            return null;
        }

        // Shunting-yard algorithm untuk konversi Infix ke Postfix (RPN)
        $outputQueue = [];
        $operatorStack = [];
        $precedence = ['+' => 1, '-' => 1, '*' => 2, '/' => 2, '^' => 3, '~' => 4];

        foreach ($tokens as $token) {
            if (is_numeric($token)) {
                $outputQueue[] = (float)$token;
            } elseif ($token === '(') {
                $operatorStack[] = $token;
            } elseif ($token === ')') {
                while (!empty($operatorStack) && end($operatorStack) !== '(') {
                    $outputQueue[] = array_pop($operatorStack);
                }
                if (empty($operatorStack)) {
                    return null; // Tanda kurung tutup tanpa pasangan
                }
                array_pop($operatorStack); // Buang '('
            } elseif (isset($precedence[$token])) {
                $isRightAssoc = ($token === '^' || $token === '~');
                while (!empty($operatorStack)) {
                    $top = end($operatorStack);
                    if ($top !== '(' && isset($precedence[$top])) {
                        $shouldPop = $isRightAssoc
                            ? ($precedence[$top] > $precedence[$token])
                            : ($precedence[$top] >= $precedence[$token]);

                        if ($shouldPop) {
                            $outputQueue[] = array_pop($operatorStack);
                            continue;
                        }
                    }
                    break;
                }
                $operatorStack[] = $token;
            }
        }

        while (!empty($operatorStack)) {
            $op = array_pop($operatorStack);
            if ($op === '(' || $op === ')') {
                return null; // Tanda kurung buka tidak pernah ditutup
            }
            $outputQueue[] = $op;
        }

        // Evaluasi RPN (Reverse Polish Notation)
        $evalStack = [];
        foreach ($outputQueue as $token) {
            if (is_numeric($token)) {
                $evalStack[] = $token;
            } elseif ($token === '~') {
                if (count($evalStack) < 1) {
                    return null;
                }
                $evalStack[] = -array_pop($evalStack);
            } else {
                if (count($evalStack) < 2) {
                    return null;
                }
                $b = array_pop($evalStack);
                $a = array_pop($evalStack);

                switch ($token) {
                    case '+': $evalStack[] = $a + $b; break;
                    case '-': $evalStack[] = $a - $b; break;
                    case '*': $evalStack[] = $a * $b; break;
                    case '/':
                        if ($b == 0) return null; // Pembagian dengan 0
                        $evalStack[] = $a / $b;
                        break;
                    case '^':
                        if (abs($b) > 200) return null;
                        $powVal = pow($a, $b);
                        if (is_nan($powVal) || is_infinite($powVal)) return null;
                        $evalStack[] = $powVal;
                        break;
                }
            }
        }

        return count($evalStack) === 1 ? (float)$evalStack[0] : null;
    }
}
