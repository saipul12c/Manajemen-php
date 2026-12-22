<?php
/**
 * Local AI Helper - Kecerdasan Buatan Lokal 100% PHP.
 *
 * Tidak memanggil API eksternal, tidak memakai model pra-terlatih, dan tidak
 * membutuhkan kuota token. Seluruh penalaran berjalan di server sekolah dengan
 * metode statistik/linguistik ringan: term-frequency cosine similarity,
 * klasifikasi berbasis kata kunci berbobot, ringkasan ekstraktif, skor risiko
 * yang dapat dijelaskan, deteksi anomali z-score, dan penyusunan narasi
 * berbasis data.
 *
 * Semua fungsi bersifat murni (tanpa efek samping) dan dapat dipakai ulang
 * oleh modul mana pun di Manajemen-PHP.
 */

if (!function_exists('localAiStopwords')) {
    /**
     * Daftar stopword Indonesia/Inggris untuk mengurangi derau pencocokan teks.
     */
    function localAiStopwords(): array {
        static $stopwords = null;
        if ($stopwords === null) {
            $stopwords = [
                'yang', 'dan', 'di', 'ke', 'dari', 'untuk', 'dengan', 'pada', 'adalah', 'ini', 'itu',
                'saya', 'anda', 'kamu', 'kami', 'kita', 'mereka', 'dia', 'tidak', 'bukan', 'akan',
                'sudah', 'belum', 'bisa', 'dapat', 'ada', 'dalam', 'oleh', 'sebagai', 'atau', 'juga',
                'karena', 'agar', 'supaya', 'jika', 'kalau', 'maka', 'saat', 'ketika', 'setelah',
                'sebelum', 'tanpa', 'tentang', 'kepada', 'terhadap', 'secara', 'lebih', 'paling',
                'sangat', 'hanya', 'masih', 'telah', 'pernah', 'sedang', 'para', 'suatu', 'sebuah',
                'mohon', 'tolong', 'halo', 'terima', 'kasih', 'nya', 'pun', 'lah', 'kah',
                'the', 'and', 'or', 'of', 'to', 'in', 'for', 'with', 'is', 'are', 'was', 'were',
                'be', 'been', 'it', 'this', 'that', 'from', 'by', 'as', 'at', 'an', 'a', 'on',
            ];
        }
        return $stopwords;
    }
}

if (!function_exists('localAiNormalize')) {
    /**
     * Normalisasi teks: huruf kecil, buang tanda baca, rapikan spasi.
     */
    function localAiNormalize(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}

if (!function_exists('localAiTokens')) {
    /**
     * Tokenisasi sederhana + pembuangan stopword.
     *
     * @return string[]
     */
    function localAiTokens(string $text): array {
        $normalized = localAiNormalize($text);
        if ($normalized === '') {
            return [];
        }
        $stop = array_flip(localAiStopwords());
        $tokens = [];
        foreach (explode(' ', $normalized) as $token) {
            if (mb_strlen($token) < 2 || isset($stop[$token])) {
                continue;
            }
            $tokens[] = $token;
        }
        return $tokens;
    }
}

if (!function_exists('localAiTermFrequency')) {
    /**
     * @param string[] $tokens
     * @return array<string,int>
     */
    function localAiTermFrequency(array $tokens): array {
        $tf = [];
        foreach ($tokens as $token) {
            $tf[$token] = ($tf[$token] ?? 0) + 1;
        }
        return $tf;
    }
}

if (!function_exists('localAiSimilarity')) {
    /**
     * Kemiripan kosinus berbasis term frequency (0..1).
     */
    function localAiSimilarity(string $a, string $b): float {
        $tfA = localAiTermFrequency(localAiTokens($a));
        $tfB = localAiTermFrequency(localAiTokens($b));
        if (!$tfA || !$tfB) {
            return 0.0;
        }
        $dot = 0.0;
        foreach ($tfA as $term => $count) {
            if (isset($tfB[$term])) {
                $dot += $count * $tfB[$term];
            }
        }
        $normA = 0.0;
        foreach ($tfA as $count) {
            $normA += $count * $count;
        }
        $normB = 0.0;
        foreach ($tfB as $count) {
            $normB += $count * $count;
        }
        if ($normA <= 0 || $normB <= 0) {
            return 0.0;
        }
        return round($dot / (sqrt($normA) * sqrt($normB)), 4);
    }
}

if (!function_exists('localAiKeywords')) {
    /**
     * Kata kunci paling sering muncul.
     *
     * @return string[]
     */
    function localAiKeywords(string $text, int $limit = 8): array {
        $tf = localAiTermFrequency(localAiTokens($text));
        if (!$tf) {
            return [];
        }
        arsort($tf);
        return array_slice(array_keys($tf), 0, max(1, $limit));
    }
}

if (!function_exists('localAiSummarize')) {
    /**
     * Ringkasan ekstraktif: memilih kalimat paling representatif berdasarkan
     * akumulasi bobot kata kunci, lalu mengembalikannya dalam urutan asli.
     */
    function localAiSummarize(string $text, int $maxSentences = 3): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || $maxSentences < 1) {
            return '';
        }
        if (mb_strlen($text) <= 280) {
            return $text;
        }
        $sentences = preg_split('/(?<=[.!?])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($sentences) <= $maxSentences) {
            return $text;
        }
        $freq = localAiTermFrequency(localAiTokens($text));
        if (!$freq) {
            return implode(' ', array_slice($sentences, 0, $maxSentences));
        }
        $scored = [];
        foreach ($sentences as $index => $sentence) {
            $tokens = localAiTokens($sentence);
            $score = 0.0;
            foreach ($tokens as $token) {
                $score += $freq[$token] ?? 0;
            }
            if ($tokens) {
                $score /= sqrt(count($tokens));
            }
            if ($index === 0) {
                $score *= 1.1;
            }
            $scored[] = ['index' => $index, 'score' => $score, 'sentence' => $sentence];
        }
        usort($scored, function (array $a, array $b): int {
            return $b['score'] <=> $a['score'] ?: $a['index'] <=> $b['index'];
        });
        $top = array_slice($scored, 0, $maxSentences);
        usort($top, function (array $a, array $b): int {
            return $a['index'] <=> $b['index'];
        });
        return implode(' ', array_column($top, 'sentence'));
    }
}

if (!function_exists('localAiClassify')) {
    /**
     * Klasifikasi teks berbasis kata kunci berbobot.
     *
     * @param array<string, string[]> $labelKeywords contoh: ['it' => ['wifi','login'], ...]
     * @return array{label:?string,score:float,confidence:float,scores:array,matched:array}
     */
    function localAiClassify(string $text, array $labelKeywords): array {
        $haystack = ' ' . localAiNormalize($text) . ' ';
        $scores = [];
        $matched = [];
        foreach ($labelKeywords as $label => $keywords) {
            $score = 0.0;
            $hits = [];
            foreach ((array)$keywords as $keyword) {
                $needle = localAiNormalize((string)$keyword);
                if ($needle === '') {
                    continue;
                }
                $count = substr_count($haystack, ' ' . $needle . ' ');
                if ($count === 0 && mb_strlen($needle) >= 4) {
                    $count = substr_count($haystack, $needle);
                }
                if ($count > 0) {
                    $weight = 1.0;
                    if (mb_strlen($needle) >= 6) {
                        $weight += 0.5;
                    }
                    if (str_contains($needle, ' ')) {
                        $weight += 0.5;
                    }
                    $score += $count * $weight;
                    $hits[] = (string)$keyword;
                }
            }
            $scores[$label] = round($score, 3);
            $matched[$label] = array_values(array_unique($hits));
        }
        arsort($scores);
        $bestLabel = $scores ? array_key_first($scores) : null;
        $total = array_sum($scores);
        $best = $bestLabel !== null ? (float)$scores[$bestLabel] : 0.0;
        $share = $total > 0 ? $best / $total : 0.0;
        $strength = min(1.0, $best / 3.0);
        return [
            'label' => $bestLabel,
            'score' => $best,
            'confidence' => round($share * (0.5 + 0.5 * $strength), 3),
            'scores' => $scores,
            'matched' => $matched,
        ];
    }
}

if (!function_exists('localAiAnswerFromKnowledge')) {
    /**
     * Cari jawaban paling relevan dari daftar pengetahuan Q&A lokal.
     *
     * @param array<int,array{question:string,answer:string}> $knowledge
     * @return array{item:array,score:float}|null
     */
    function localAiAnswerFromKnowledge(string $question, array $knowledge, float $minScore = 0.35): ?array {
        $best = null;
        $bestScore = 0.0;
        $questionTokens = localAiTokens($question);
        foreach ($knowledge as $item) {
            $candidate = (string)($item['question'] ?? '');
            if ($candidate === '') {
                continue;
            }
            $score = localAiSimilarity($question, $candidate);
            $overlap = count(array_intersect($questionTokens, localAiTokens($candidate)));
            $score += $overlap * 0.05;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $item;
            }
        }
        if ($best === null || $bestScore < $minScore) {
            return null;
        }
        return ['item' => $best, 'score' => round($bestScore, 3)];
    }
}

if (!function_exists('localAiTriageTicket')) {
    /**
     * Triase tiket bantuan / pesan kontak: kategori, prioritas, kata kunci,
     * dan ringkasan. Sepenuhnya lokal dan dapat dijelaskan.
     *
     * @param string $domain 'support' (general/it/facilities/academic/finance/other)
     *                       atau 'contact' (ppdb/akademik/keuangan/teknis/saran/umum)
     * @return array{category:string,priority:string,confidence:float,keywords:string[],summary:string,reason:string}
     */
    function localAiTriageTicket(string $subject, string $description, string $domain = 'support'): array {
        $text = trim($subject . ' ' . $description);

        $supportTaxonomy = [
            'it' => ['jaringan', 'internet', 'wifi', 'komputer', 'laptop', 'printer', 'aplikasi', 'login', 'akun', 'password', 'email', 'sistem', 'server', 'database', 'error', 'web', 'lms', 'zoom', 'pwa', 'apk', 'offline', 'sinkronisasi', 'qrcode'],
            'facilities' => ['ruang', 'kelas', 'gedung', 'ac', 'pendingin', 'listrik', 'lampu', 'kursi', 'meja', 'pintu', 'toilet', 'atap', 'bocor', 'fasilitas', 'proyektor', 'papan', 'lantai', 'kunci', 'kebersihan'],
            'academic' => ['nilai', 'rapor', 'ujian', 'cbt', 'jadwal', 'guru', 'mapel', 'tugas', 'belajar', 'kkm', 'remedial', 'naik kelas', 'ijazah', 'prestasi', 'ekstrakurikuler', 'kelulusan'],
            'finance' => ['spp', 'tagihan', 'pembayaran', 'bayar', 'uang', 'transfer', 'kuitansi', 'beasiswa', 'gaji', 'honor', 'biaya', 'lunas', 'qris', 'va', 'tabungan', 'kantin', 'bendahara'],
            'other' => ['surat', 'legalisir', 'mutasi', 'pindah', 'buku induk', 'data siswa', 'administrasi', 'dokumen', 'arsip', 'dispensasi', 'cuti'],
            'general' => ['bantuan', 'informasi', 'tanya', 'bagaimana', 'prosedur', 'konsultasi', 'selamat', 'terima kasih'],
        ];
        $contactTaxonomy = [
            'ppdb' => ['ppdb', 'pendaftaran', 'calon siswa', 'siswa baru', 'gelombang', 'kuota', 'zonasi', 'jalur', 'daftar ulang', 'seleksi', 'kartu pendaftaran'],
            'akademik' => ['nilai', 'rapor', 'ujian', 'jadwal', 'guru', 'mapel', 'tugas', 'belajar', 'kkm', 'remedial', 'naik kelas', 'ijazah', 'kelulusan', 'kurikulum'],
            'keuangan' => ['spp', 'tagihan', 'pembayaran', 'bayar', 'transfer', 'kuitansi', 'beasiswa', 'biaya', 'lunas', 'qris', 'va', 'bendahara', 'uang'],
            'teknis' => ['login', 'akun', 'password', 'wifi', 'internet', 'error', 'aplikasi', 'portal', 'website', 'web', 'pwa', 'apk', 'offline', 'qr'],
            'saran' => ['saran', 'kritik', 'masukan', 'usul', 'pengaduan', 'keluhan', 'perbaiki', 'harapan'],
            'umum' => ['informasi', 'tanya', 'bagaimana', 'prosedur', 'jam', 'alamat', 'kontak', 'layanan', 'terima kasih'],
        ];

        $taxonomy = $domain === 'contact' ? $contactTaxonomy : $supportTaxonomy;
        $classification = localAiClassify($text, $taxonomy);
        $fallback = $domain === 'contact' ? 'umum' : 'general';
        $category = ($classification['score'] ?? 0) >= 1.0 ? (string)$classification['label'] : $fallback;

        $normalized = ' ' . localAiNormalize($text) . ' ';
        $urgentWords = ['darurat', 'mendesak', 'segera', 'kritis', 'penting sekali', 'tidak bisa login', 'tidak bisa akses', 'data hilang', 'hilang', 'bocor', 'kebakaran', 'mati', 'down', 'error 500', 'tidak bisa bayar', 'kehilangan', 'terblokir'];
        $highWords = ['gagal', 'error', 'rusak', 'tidak bisa', 'tidak muncul', 'salah', 'tertahan', 'ditolak', 'pending', 'belum masuk', 'tidak masuk', 'belum lunas', 'tidak terbaca', 'terpotong', 'padahal sudah'];
        $lowWords = ['tanya', 'informasi', 'bagaimana', 'cara', 'mohon penjelasan', 'konsultasi', 'saran', 'usul'];

        $priority = 'normal';
        $reasonWords = [];
        foreach ([['urgent', $urgentWords], ['high', $highWords], ['low', $lowWords]] as [$candidate, $words]) {
            foreach ($words as $word) {
                if (str_contains($normalized, ' ' . $word . ' ')) {
                    $priority = $candidate;
                    $reasonWords[] = $word;
                }
            }
            if ($priority !== 'normal') {
                break;
            }
        }

        $keywords = localAiKeywords($text, 6);
        $reasonParts = [];
        if ($classification['score'] > 0) {
            $reasonParts[] = 'kata kunci kategori: ' . implode(', ', array_slice($classification['matched'][$classification['label']] ?? [], 0, 4));
        }
        if ($reasonWords) {
            $reasonParts[] = 'indikator prioritas: ' . implode(', ', array_unique($reasonWords));
        }
        if (!$reasonParts) {
            $reasonParts[] = 'tidak ada indikator kuat; memakai kategori default';
        }

        return [
            'category' => $category,
            'priority' => $priority,
            'confidence' => (float)$classification['confidence'],
            'keywords' => $keywords,
            'summary' => localAiSummarize($description !== '' ? $description : $subject, 2),
            'reason' => implode('; ', $reasonParts),
        ];
    }
}

if (!function_exists('localAiDraftReply')) {
    /**
     * Draf balasan resmi berbasis template kategori (tanpa model generatif).
     */
    function localAiDraftReply(string $ticketCode, string $subject, string $message, string $category, string $schoolName = 'Sekolah'): string {
        $categorySteps = [
            'ppdb' => 'Untuk PPDB, silakan cek jadwal gelombang, jalur, dan status berkas pada portal PPDB sekolah.',
            'akademik' => 'Kami teruskan ke bagian kurikulum untuk ditinjau bersama guru mata pelajaran terkait.',
            'keuangan' => 'Kami teruskan ke bendahara sekolah; mohon siapkan bukti transfer dan nomor tagihan bila ada.',
            'teknis' => 'Untuk kendala teknis, mohon sertakan username/NISN, perangkat, dan tangkapan layar pesan galat.',
            'saran' => 'Masukan Anda kami catat sebagai bahan evaluasi layanan sekolah.',
            'umum' => 'Kami akan menindaklanjuti pesan Anda ke unit layanan yang sesuai.',
        ];
        $step = $categorySteps[strtolower($category)] ?? $categorySteps['umum'];
        $issue = localAiSummarize($subject . ' - ' . $message, 1);
        if (mb_strlen($issue) > 160) {
            $issue = mb_substr($issue, 0, 157) . '...';
        }
        return "Halo, terima kasih telah menghubungi {$schoolName}. Kami menerima pesan Anda [{$ticketCode}] terkait \"{$issue}\". {$step} Kami akan menghubungi Anda kembali setelah ditinjau oleh petugas. Salam, Tata Usaha {$schoolName}.";
    }
}

if (!function_exists('localAiRiskScore')) {
    /**
     * Skor risiko explainable dari beberapa sinyal.
     *
     * Setiap sinyal:
     *   ['key'=>'attendance','label'=>'Alpa berulang','value'=>6,'threshold'=>3,
     *    'weight'=>1.5,'direction'=>'above'|'below','unit'=>'hari']
     *
     * @return array{score:int,severity:string,factors:array,summary:string}
     */
    function localAiRiskScore(array $signals): array {
        $factors = [];
        $total = 0.0;
        foreach ($signals as $key => $signal) {
            if (!is_array($signal)) {
                continue;
            }
            $label = (string)($signal['label'] ?? ucfirst((string)$key));
            $value = (float)($signal['value'] ?? 0);
            $threshold = (float)($signal['threshold'] ?? 1);
            $weight = (float)($signal['weight'] ?? 1.0);
            $direction = (string)($signal['direction'] ?? 'above');
            $unit = (string)($signal['unit'] ?? '');

            if ($direction === 'below') {
                $excess = max(0.0, $threshold - $value);
                $ratio = $threshold > 0 ? $excess / $threshold : ($excess > 0 ? 1.0 : 0.0);
                $triggered = $value < $threshold;
            } else {
                $excess = max(0.0, $value - $threshold);
                $ratio = $threshold > 0 ? $excess / $threshold : ($excess > 0 ? 1.0 : 0.0);
                $triggered = $value > $threshold;
            }

            if (!$triggered) {
                continue;
            }

            $contribution = min(4.0, $ratio) * max(0.1, $weight);
            $total += $contribution;
            $factors[] = [
                'key' => (string)$key,
                'label' => $label,
                'value' => $value,
                'threshold' => $threshold,
                'direction' => $direction,
                'unit' => $unit,
                'contribution' => round($contribution, 2),
                'explanation' => ($direction === 'below'
                    ? "{$label}: {$value}{$unit} di bawah ambang {$threshold}{$unit}"
                    : "{$label}: {$value}{$unit} melewati ambang {$threshold}{$unit}"),
            ];
        }

        $score = (int)round(100 * (1 - exp(-$total / 3)));
        $severity = $score >= 65 ? 'high' : ($score >= 35 ? 'medium' : 'low');
        usort($factors, function (array $a, array $b): int {
            return $b['contribution'] <=> $a['contribution'];
        });
        $summary = $factors
            ? 'Faktor dominan: ' . $factors[0]['label'] . ' (kontribusi ' . $factors[0]['contribution'] . ').'
            : 'Tidak ada indikator yang melewati ambang.';
        return [
            'score' => $score,
            'severity' => $severity,
            'factors' => $factors,
            'summary' => $summary,
        ];
    }
}

if (!function_exists('localAiAnomalyScores')) {
    /**
     * Deteksi anomali statistik dengan z-score.
     *
     * @param float[] $values
     * @return array{mean:float,stddev:float,items:array}
     */
    function localAiAnomalyScores(array $values, float $threshold = 2.5): array {
        $values = array_values(array_map('floatval', $values));
        $count = count($values);
        if ($count === 0) {
            return ['mean' => 0.0, 'stddev' => 0.0, 'items' => []];
        }
        $mean = array_sum($values) / $count;
        $variance = 0.0;
        foreach ($values as $value) {
            $variance += ($value - $mean) ** 2;
        }
        $variance /= $count;
        $stddev = sqrt($variance);
        $items = [];
        foreach ($values as $index => $value) {
            $z = $stddev > 0 ? ($value - $mean) / $stddev : 0.0;
            $items[] = [
                'index' => $index,
                'value' => $value,
                'z' => round($z, 2),
                'is_anomaly' => abs($z) >= $threshold,
            ];
        }
        return ['mean' => round($mean, 2), 'stddev' => round($stddev, 2), 'items' => $items];
    }
}

if (!function_exists('localAiRankByQuery')) {
    /**
     * Ranking pencarian semantik ringan untuk daftar data.
     *
     * @param array<int,array> $items
     * @param string[] $fields field yang digabung sebagai dokumen
     * @return array<int,array> item dengan tambahan key _ai_score, terurut menurun
     */
    function localAiRankByQuery(array $items, string $query, array $fields, int $limit = 0): array {
        $query = trim($query);
        if ($query === '') {
            return $items;
        }
        $queryNormalized = localAiNormalize($query);
        $queryTokens = localAiTokens($query);
        $ranked = [];
        foreach ($items as $item) {
            $parts = [];
            foreach ($fields as $field) {
                $value = $item[$field] ?? '';
                if (is_scalar($value) && trim((string)$value) !== '') {
                    $parts[] = (string)$value;
                }
            }
            $document = implode(' ', $parts);
            if ($document === '') {
                continue;
            }
            $score = localAiSimilarity($query, $document);
            $documentNormalized = localAiNormalize($document);
            if ($queryNormalized !== '' && str_contains($documentNormalized, $queryNormalized)) {
                $score += 1.0;
            }
            $overlap = count(array_intersect($queryTokens, localAiTokens($document)));
            $score += $overlap * 0.05;
            if ($score <= 0) {
                continue;
            }
            $item['_ai_score'] = round($score, 4);
            $ranked[] = $item;
        }
        usort($ranked, function (array $a, array $b): int {
            return $b['_ai_score'] <=> $a['_ai_score'];
        });
        return $limit > 0 ? array_slice($ranked, 0, $limit) : $ranked;
    }
}

if (!function_exists('localAiRecommendBooks')) {
    /**
     * Rekomendasi buku berbasis afinitas kategori/penulis dari riwayat pinjam.
     *
     * @param array<int,array> $history baris riwayat (category, author, title)
     * @param array<int,array> $catalog katalog buku (id, title, author, category, stock_available, avg_rating)
     * @return array<int,array>
     */
    function localAiRecommendBooks(array $history, array $catalog, int $limit = 5): array {
        if (!$catalog) {
            return [];
        }
        $categoryCount = [];
        $authorCount = [];
        $borrowedTitles = [];
        foreach ($history as $row) {
            $category = mb_strtolower(trim((string)($row['category'] ?? '')));
            $author = mb_strtolower(trim((string)($row['author'] ?? '')));
            $title = mb_strtolower(trim((string)($row['title'] ?? '')));
            if ($category !== '') {
                $categoryCount[$category] = ($categoryCount[$category] ?? 0) + 1;
            }
            if ($author !== '') {
                $authorCount[$author] = ($authorCount[$author] ?? 0) + 1;
            }
            if ($title !== '') {
                $borrowedTitles[$title] = true;
            }
        }
        $maxCategory = $categoryCount ? max($categoryCount) : 0;
        $maxAuthor = $authorCount ? max($authorCount) : 0;

        $ranked = [];
        foreach ($catalog as $book) {
            if ((int)($book['stock_available'] ?? 1) <= 0) {
                continue;
            }
            $title = mb_strtolower(trim((string)($book['title'] ?? '')));
            if ($title !== '' && isset($borrowedTitles[$title])) {
                continue;
            }
            $category = mb_strtolower(trim((string)($book['category'] ?? '')));
            $author = mb_strtolower(trim((string)($book['author'] ?? '')));
            $score = 0.0;
            $reasons = [];
            if ($maxCategory > 0 && isset($categoryCount[$category])) {
                $score += 0.6 * ($categoryCount[$category] / $maxCategory);
                $reasons[] = 'kategori ' . $category;
            }
            if ($maxAuthor > 0 && isset($authorCount[$author])) {
                $score += 0.4 * ($authorCount[$author] / $maxAuthor);
                $reasons[] = 'penulis ' . $author;
            }
            $rating = (float)($book['avg_rating'] ?? 0);
            if ($rating > 0) {
                $score += 0.1 * min(1.0, $rating / 5);
                $reasons[] = 'rating ' . $rating;
            }
            if ($score <= 0) {
                continue;
            }
            $book['_ai_score'] = round($score, 3);
            $book['_ai_reason'] = $reasons ? 'Cocok dengan ' . implode(', ', $reasons) : 'Rekomendasi umum';
            $ranked[] = $book;
        }
        usort($ranked, function (array $a, array $b): int {
            return $b['_ai_score'] <=> $a['_ai_score'];
        });
        return array_slice($ranked, 0, max(1, $limit));
    }
}

if (!function_exists('localAiItemAdvice')) {
    /**
     * Saran revisi butir soal CBT dari indeks kesukaran (P), daya beda (D),
     * dan sebaran pengecoh.
     *
     * @param array<string,int> $distractors sebaran jawaban A/B/C/D/E
     * @return array{level:string,label:string,advice:string,actions:string[]}
     */
    function localAiItemAdvice(float $p, float $d, array $distractors, string $correct, int $totalN = 0): array {
        $actions = [];
        $level = 'ok';
        $label = 'Baik';

        if ($totalN > 0 && $totalN < 4) {
            return [
                'level' => 'info',
                'label' => 'Data terbatas',
                'advice' => 'Jumlah peserta masih terlalu kecil untuk analisis yang stabil; kumpulkan minimal 4 peserta.',
                'actions' => ['Gunakan hasil ini sebagai indikasi awal saja.'],
            ];
        }

        if ($d < 0) {
            $level = 'critical';
            $label = 'Periksa kunci';
            $actions[] = 'Kemungkinan kunci jawaban tertukar atau soal bias.';
            $actions[] = 'Periksa ulang kunci dan redaksi pertanyaan sebelum dipakai lagi.';
        } elseif ($d < 0.2) {
            $level = 'warning';
            $label = 'Revisi total';
            $actions[] = 'Daya beda rendah: soal belum membedakan kelompok atas dan bawah.';
            $actions[] = 'Revisi redaksi/opsi atau keluarkan dari instrumen.';
        } elseif ($d < 0.4) {
            $level = 'warning';
            $label = 'Revisi ringan';
            $actions[] = 'Daya beda cukup; perbaiki pengecoh yang lemah.';
        }

        if ($p > 0.85) {
            $level = $level === 'critical' ? $level : 'warning';
            $label = $label === 'Baik' ? 'Terlalu mudah' : $label;
            $actions[] = 'Terlalu mudah: naikkan tingkat kognitif atau ubah opsi.';
        } elseif ($p < 0.2) {
            $level = $level === 'critical' ? $level : 'warning';
            $label = $label === 'Baik' ? 'Terlalu sukar' : $label;
            $actions[] = 'Terlalu sukar: periksa petunjuk, bahasa, dan materi prasyarat.';
        }

        $correct = strtoupper(trim($correct));
        $correctCount = (int)($distractors[$correct] ?? 0);
        foreach ($distractors as $option => $count) {
            $option = strtoupper((string)$option);
            $count = (int)$count;
            if ($option === $correct) {
                continue;
            }
            if ($count === 0 && $correctCount > 0) {
                $actions[] = "Pengecoh {$option} tidak dipilih satu pun; ganti opsi tersebut.";
            } elseif ($count > $correctCount) {
                $actions[] = "Pengecoh {$option} ({$count}) lebih menarik daripada kunci ({$correctCount}); periksa kembali.";
            }
        }

        if (!$actions) {
            return [
                'level' => 'ok',
                'label' => 'Baik',
                'advice' => 'Kualitas butir baik: kesukaran dan daya beda dalam rentang wajar.',
                'actions' => ['Butir layak disimpan ke bank soal.'],
            ];
        }
        return [
            'level' => $level,
            'label' => $label,
            'advice' => implode(' ', $actions),
            'actions' => $actions,
        ];
    }
}

if (!function_exists('localAiReportNarrative')) {
    /**
     * Narasi rapor dua sisi (capaian tertinggi & perlu peningkatan) dari
     * komponen nilai nyata siswa, bukan template per rentang nilai.
     *
     * @param array{subject:string,score:float,kkm:float,predicate:string,components:array,attendance:float} $context
     * @return array{strength:string,growth:string}
     */
    function localAiReportNarrative(array $context): array {
        $subject = (string)($context['subject'] ?? 'mata pelajaran');
        $score = (float)($context['score'] ?? 0);
        $kkm = (float)($context['kkm'] ?? 75);
        $predicate = (string)($context['predicate'] ?? '-');
        $attendance = (float)($context['attendance'] ?? 100);
        $showPredicate = (bool)($context['show_predicate'] ?? true);
        $showThreshold = (bool)($context['show_threshold'] ?? true);
        $components = [];
        foreach ((array)($context['components'] ?? []) as $name => $value) {
            if ($value !== null && is_numeric($value)) {
                $components[(string)$name] = (float)$value;
            }
        }
        arsort($components);

        $strength = "Pada mata pelajaran {$subject}, ananda memperoleh nilai akhir " . rtrim(rtrim(number_format($score, 1, '.', ''), '0'), '.') . ($showPredicate ? " (predikat {$predicate})" : '') . ".";
        $growth = '';

        if ($components) {
            $strongestName = (string)array_key_first($components);
            $strongestValue = (float)$components[$strongestName];
            $weakestName = (string)array_key_last($components);
            $weakestValue = (float)$components[$weakestName];

            if ($strongestName === $weakestName) {
                $strength .= " Seluruh komponen (tugas, ulangan, ujian, presensi) relatif merata.";
                $growth = 'Pertahankan konsistensi dan perkaya latihan soal tingkat lanjut.';
            } else {
                $strength .= " Kekuatan utama terlihat pada {$strongestName} ({$strongestValue}).";
                $spread = $strongestValue - $weakestValue;
                if ($spread >= 10) {
                    $growth = "Terdapat jurang {$spread} poin antara {$strongestName} dan {$weakestName} ({$weakestValue}); prioritaskan latihan terarah pada {$weakestName}.";
                } else {
                    $growth = "Komponen {$weakestName} ({$weakestValue}) paling rendah; latihan rutin pada bagian ini akan membantu pemerataan capaian.";
                }
            }
        }

        if ($showThreshold) {
            if ($score < $kkm) {
                $growth .= " Nilai akhir masih di bawah KKTP {$kkm}, sehingga disarankan remedial dan pendampingan intensif.";
            } elseif (!$components || $weakestValue >= $kkm) {
                $growth .= " Capaian telah memenuhi KKTP {$kkm}; tingkatkan pada materi berikutnya.";
            }
        }

        if ($attendance < 90) {
            $growth .= " Kehadiran " . rtrim(rtrim(number_format($attendance, 1, '.', ''), '0'), '.') . "% turut memengaruhi capaian; tingkatkan kehadiran agar tidak tertinggal materi.";
        }

        return [
            'strength' => trim($strength),
            'growth' => trim($growth !== '' ? $growth : 'Pertahankan konsistensi belajar dan pembiasaan literasi mandiri.'),
        ];
    }
}

if (!function_exists('localAiP5Note')) {
    /**
     * Catatan proses P5 per siswa dari predikat tiap dimensi. Menggantikan
     * template bergilir dengan narasi yang sesuai kombinasi capaian siswa.
     *
     * @param array<string,string> $dimensionPredicates nama dimensi => BB|MB|BSH|SB
     */
    function localAiP5Note(array $dimensionPredicates, string $theme = ''): string {
        $rank = ['BB' => 1, 'MB' => 2, 'BSH' => 3, 'SB' => 4];
        $labels = [
            'BB' => 'Belum Berkembang',
            'MB' => 'Mulai Berkembang',
            'BSH' => 'Berkembang Sesuai Harapan',
            'SB' => 'Sangat Berkembang',
        ];
        if (!$dimensionPredicates) {
            return 'Belum ada capaian rubrik yang dinilai; catatan proses dapat disusun setelah fasilitator mengisi predikat dimensi.';
        }
        $sorted = $dimensionPredicates;
        uasort($sorted, function ($a, $b) use ($rank): int {
            return ($rank[$b] ?? 0) <=> ($rank[$a] ?? 0);
        });
        $dominantDimension = (string)array_key_first($sorted);
        $dominantCode = (string)$sorted[$dominantDimension];
        $growthDimension = (string)array_key_last($sorted);
        $growthCode = (string)$sorted[$growthDimension];
        $dominantLabel = $labels[$dominantCode] ?? 'sesuai harapan';
        $growthLabel = $labels[$growthCode] ?? 'sesuai harapan';

        $opening = $theme !== ''
            ? "Pada projek bertema \"{$theme}\","
            : 'Selama projek berlangsung,';
        $parts = [$opening . " ananda menunjukkan perkembangan {$dominantLabel} pada dimensi {$dominantDimension}."];

        if (($rank[$growthCode] ?? 0) <= 2) {
            $parts[] = "Dimensi {$growthDimension} masih berada pada tahap {$growthLabel}, sehingga perlu pendampingan, contoh konkret, dan latihan kolaborasi yang lebih terarah.";
        } elseif (($rank[$growthCode] ?? 0) === 3) {
            $parts[] = "Dimensi {$growthDimension} sudah berkembang sesuai harapan dan dapat ditingkatkan menjadi sangat berkembang melalui peran aktif dalam kelompok.";
        } else {
            $parts[] = 'Seluruh dimensi yang dinilai telah mencapai tahap sangat berkembang; pertahankan sikap reflektif, kepemimpinan positif, dan kepedulian sosial.';
        }

        $parts[] = 'Ananda diharapkan terus mengaitkan pengalaman projek ini dengan kebiasaan belajar sehari-hari dan kehidupan di lingkungan sekolah.';
        return implode(' ', $parts);
    }
}
