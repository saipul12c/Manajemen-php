<?php
/**
 * Multi-Language (i18n) Helper - Indonesia (id) & English (en)
 * Manajemen-PHP
 *
 * Kamus tersimpan di lang/id.php dan lang/en.php.
 * Konvensi kunci: "modul.bagian.label" (bebas titik untuk kunci lama).
 */

if (!function_exists('getSupportedLangs')) {
    function getSupportedLangs(): array {
        return ['id', 'en'];
    }
}

if (!function_exists('getReplyLang')) {
    /**
     * Bahasa balasan yang benar-benar tersedia: bahasa terdeteksi bila
     * didukung kamus, selain itu bahasa aplikasi yang sedang aktif.
     * Deteksi bahasa tetap luas (detectTextLanguage), tetapi balasan hanya
     * dibuat untuk bahasa di getSupportedLangs().
     */
    function getReplyLang(?string $detected = null): string {
        if ($detected !== null && trim($detected) !== '') {
            $detected = trim($detected);
            // Jalur cepat untuk bahasa yang paling sering dipakai.
            if ($detected === 'id' || $detected === 'en') {
                return $detected;
            }
            $base = strtolower(explode('-', str_replace('_', '-', $detected))[0]);
            if (in_array($base, getSupportedLangs(), true)) {
                return $base;
            }
        }
        return getCurrentLang();
    }
}

if (!function_exists('getCurrentLang')) {
    function getCurrentLang(): string {
        // Ditulis sekali per request: __t() memanggil fungsi ini untuk setiap string,
        // dan setcookie() pada tiap panggilan akan mengirim banyak header Set-Cookie duplikat.
        static $cookie_written = false;
        if (isset($_GET['lang']) && in_array($_GET['lang'], getSupportedLangs(), true)) {
            $lang = $_GET['lang'];
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['app_lang'] = $lang;
            }
            // Cookie dipakai sebagai fallback untuk halaman tanpa sesi.
            // Gunakan @ agar tidak memunculkan warning bila header sudah terkirim.
            if (!$cookie_written) {
                @setcookie('app_lang', $lang, [
                    'expires' => time() + (86400 * 30),
                    'path' => '/',
                    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
                $cookie_written = true;
            }
            return $lang;
        }
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['app_lang']) && in_array($_SESSION['app_lang'], getSupportedLangs(), true)) {
            return $_SESSION['app_lang'];
        }
        if (!empty($_COOKIE['app_lang']) && in_array($_COOKIE['app_lang'], getSupportedLangs(), true)) {
            return $_COOKIE['app_lang'];
        }
        return 'id';
    }
}

if (!function_exists('getTranslations')) {
    function getTranslations(): array {
        static $dict = null;
        if ($dict === null) {
            $dict = [];
            foreach (getSupportedLangs() as $langCode) {
                $file = __DIR__ . '/../lang/' . $langCode . '.php';
                $dict[$langCode] = is_file($file) ? require $file : [];
            }
        }
        return $dict;
    }
}

if (!function_exists('__t')) {
    function __t(string $key, ?string $default = null): string {
        $dict = getTranslations();
        $lang = getCurrentLang();
        if (isset($dict[$lang][$key])) {
            return $dict[$lang][$key];
        }
        // Fallback ke Bahasa Indonesia, lalu ke default.
        if (isset($dict['id'][$key])) {
            return $dict['id'][$key];
        }
        return $default ?? $key;
    }
}

if (!function_exists('langSwitchUrl')) {
    /**
     * Bangun URL untuk mengganti bahasa tanpa kehilangan path & query saat ini.
     */
    function langSwitchUrl(string $lang): string {
        if (!in_array($lang, getSupportedLangs(), true)) {
            $lang = 'id';
        }
        $params = $_GET;
        $params['lang'] = $lang;
        return '?' . http_build_query($params);
    }
}

if (!function_exists('i18nInterpolate')) {
    /**
     * Isi placeholder ":nama" / "{nama}" pada teks terjemahan.
     */
    function i18nInterpolate(string $text, array $params): string {
        if ($params === []) {
            return $text;
        }
        // Ganti dalam satu lintasan agar placeholder yang berprefix sama
        // (mis. ':to' vs ':total', ':page' vs ':pages') tidak saling menimpa.
        $names = array_map('strval', array_keys($params));
        usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $alt = implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), $names));
        $result = preg_replace_callback(
            '/:(' . $alt . ')(?![A-Za-z0-9_])|\{(' . $alt . ')\}/',
            static function (array $m) use ($params): string {
                $name = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                return (string) $params[$name];
            },
            $text
        );
        return $result ?? $text;
    }
}

if (!function_exists('__tf')) {
    /**
     * Terjemahan dengan interpolasi placeholder: ":nama" atau "{nama}".
     *
     * __tf('exam.score', ['score' => 90, 'total' => 100])
     */
    function __tf(string $key, array $params = [], ?string $default = null): string {
        return i18nInterpolate(__t($key, $default), $params);
    }
}

if (!function_exists('__tLang')) {
    /**
     * Terjemahan untuk bahasa tertentu tanpa mengubah bahasa aktif request.
     * Dipakai modul yang perlu menjawab dalam bahasa berbeda dari bahasa halaman (mis. Sentinel AI).
     */
    function __tLang(string $key, ?string $lang = null, ?string $default = null): string {
        $lang = getReplyLang($lang);
        $dict = getTranslations();
        if (isset($dict[$lang][$key])) {
            return $dict[$lang][$key];
        }
        if (isset($dict['id'][$key])) {
            return $dict['id'][$key];
        }
        return $default ?? $key;
    }
}

if (!function_exists('__tfLang')) {
    /**
     * Seperti __tf(), tetapi bahasa dapat ditentukan eksplisit.
     */
    function __tfLang(string $key, array $params = [], ?string $lang = null, ?string $default = null): string {
        return i18nInterpolate(__tLang($key, $lang, $default), $params);
    }
}

if (!function_exists('detectLanguageProfiles')) {
    /**
     * Profil kata fungsi per bahasa Latin untuk deteksi bahasa.
     *
     * Bobot 2 = penanda khas bahasa tersebut, bobot 1 = kata pendukung yang
     * lazim dipakai bersama bahasa lain (mis. "la", "de", "que"). Penanda
     * multi-kata sengaja dihindari agar pencocokan cukup memakai token tunggal.
     * Daftar ini dapat diperluas tanpa batas selama tidak ada bahasa yang
     * memakai kata yang sama dengan bobot tinggi di dua bahasa.
     *
     * @return array<string,array<string,int>>
     */
    function detectLanguageProfiles(): array {
        static $profiles = null;
        if ($profiles !== null) {
            return $profiles;
        }
        return $profiles = [
            'id' => [
                'bagaimana' => 2, 'apakah' => 2, 'siapa' => 2, 'kapan' => 2, 'dimana' => 2, 'mana' => 1,
                'mengapa' => 2, 'kenapa' => 2, 'berapa' => 2, 'tolong' => 2, 'terima' => 2, 'kasih' => 1,
                'yang' => 1, 'dan' => 1, 'untuk' => 1, 'dengan' => 1, 'tidak' => 1, 'sudah' => 1,
                'belum' => 1, 'saya' => 1, 'aku' => 1, 'kamu' => 1, 'bisa' => 1, 'mau' => 1,
                'ingin' => 1, 'apa' => 1, 'nama' => 1, 'kabar' => 1, 'harga' => 1, 'buku' => 1,
                'hilang' => 1, 'sekolah' => 1, 'nilai' => 1, 'absensi' => 1, 'pembayaran' => 1,
                'kelas' => 1, 'guru' => 1, 'siswa' => 1, 'jadwal' => 1, 'ujian' => 1,
                'perpustakaan' => 1, 'tagihan' => 1, 'orang' => 1, 'tua' => 1, 'wali' => 1, 'surat' => 1,
            ],
            'en' => [
                'what' => 2, 'how' => 2, 'where' => 2, 'when' => 2, 'why' => 2, 'who' => 2,
                'please' => 2, 'thank' => 2, 'thanks' => 2, 'hello' => 2, 'hi' => 2, 'hey' => 2,
                'goodbye' => 2, 'morning' => 2, 'joke' => 2,
                'the' => 1, 'and' => 1, 'for' => 1, 'with' => 1, 'not' => 1, 'already' => 1,
                'i' => 1, 'my' => 1, 'me' => 1, 'you' => 1, 'your' => 1, 'is' => 1, 'are' => 1,
                'can' => 1, 'could' => 1, 'want' => 1, 'need' => 1, 'school' => 1, 'grade' => 1,
                'grades' => 1, 'attendance' => 1, 'payment' => 1, 'class' => 1, 'teacher' => 1,
                'student' => 1, 'schedule' => 1, 'exam' => 1, 'library' => 1, 'bill' => 1,
                'parent' => 1, 'letter' => 1, 'information' => 1, 'help' => 1,
            ],
            'ms' => [
                'kerana' => 2, 'ialah' => 2, 'manakala' => 2, 'bagaimanakah' => 2, 'siapakah' => 2,
                'anda' => 1, 'boleh' => 1, 'mereka' => 1, 'kah' => 1, 'lah' => 1, 'tak' => 1,
            ],
            'jv' => [
                'arep' => 2, 'piye' => 2, 'opo' => 2, 'kowe' => 2, 'ora' => 2, 'wis' => 2,
                'durung' => 2, 'takon' => 2, 'matur' => 2, 'nuwun' => 2, 'saking' => 2,
                'punika' => 2, 'menika' => 2, 'monggo' => 2, 'mboten' => 2, 'kulo' => 2,
                'kula' => 2, 'sugeng' => 2, 'enjing' => 2, 'sonten' => 2, 'dalu' => 2,
                'nggih' => 2, 'wonten' => 2, 'menopo' => 2, 'pripun' => 2, 'kados' => 2,
                'badhe' => 2, 'sampun' => 2, 'dereng' => 2, 'neng' => 1,
            ],
            'su' => [
                'abdi' => 2, 'anjeun' => 2, 'kumaha' => 2, 'naha' => 2, 'ieu' => 2, 'moal' => 2,
                'bade' => 2, 'punten' => 2, 'hatur' => 2, 'nuhun' => 2, 'mangga' => 2, 'saha' => 2,
                'naon' => 2, 'atuh' => 2, 'henteu' => 2, 'eta' => 1, 'can' => 1, 'geus' => 1,
                'mah' => 1, 'teh' => 1, 'keur' => 1,
            ],
            'es' => [
                'que' => 2, 'como' => 2, 'dónde' => 2, 'cuándo' => 2, 'porqué' => 2, 'quién' => 2,
                'hola' => 2, 'gracias' => 2, 'necesito' => 2, 'quiero' => 2, 'puedes' => 2,
                'el' => 1, 'la' => 1, 'los' => 1, 'las' => 1, 'de' => 1, 'en' => 1, 'y' => 1,
                'es' => 1, 'por' => 1, 'para' => 1, 'con' => 1, 'una' => 1, 'un' => 1,
                'mi' => 1, 'ayuda' => 1, 'favor' => 1,
            ],
            'pt' => [
                'onde' => 2, 'quando' => 2, 'porquê' => 2, 'quem' => 2, 'olá' => 2, 'obrigado' => 2,
                'obrigada' => 2, 'preciso' => 2, 'quero' => 2, 'você' => 2,
                'que' => 2, 'como' => 2, 'o' => 1, 'a' => 1, 'os' => 1, 'as' => 1, 'de' => 1,
                'em' => 1, 'e' => 1, 'é' => 1, 'para' => 1, 'com' => 1, 'um' => 1, 'uma' => 1,
                'ajuda' => 1,
            ],
            'fr' => [
                'qui' => 2, 'où' => 2, 'quand' => 2, 'pourquoi' => 2, 'bonjour' => 2, 'merci' => 2,
                'que' => 2, 'comment' => 1,
                'le' => 1, 'la' => 1, 'les' => 1, 'des' => 1, 'est' => 1, 'et' => 1, 'pour' => 1,
                'dans' => 1, 'avec' => 1, 'une' => 1, 'un' => 1, 'je' => 1, 'tu' => 1, 'vous' => 1,
                'nous' => 1, 'besoin' => 1, 'aider' => 1,
            ],
            'it' => [
                'che' => 2, 'è' => 2, 'come' => 2, 'dove' => 2, 'quando' => 2, 'perché' => 2,
                'chi' => 2, 'ciao' => 2, 'grazie' => 2, 'posso' => 2,
                'il' => 1, 'lo' => 1, 'la' => 1, 'gli' => 1, 'le' => 1, 'di' => 1, 'in' => 1,
                'e' => 1, 'per' => 1, 'con' => 1, 'un' => 1, 'una' => 1, 'io' => 1, 'tu' => 1,
                'aiuto' => 1,
            ],
            'de' => [
                'und' => 2, 'ist' => 2, 'nicht' => 2, 'ich' => 2, 'wie' => 2, 'wo' => 2,
                'wann' => 2, 'warum' => 2, 'bitte' => 2, 'danke' => 2, 'brauche' => 2,
                'der' => 1, 'die' => 1, 'das' => 1, 'du' => 1, 'sie' => 1, 'wir' => 1, 'was' => 1,
                'mit' => 1, 'für' => 1, 'ein' => 1, 'eine' => 1, 'mein' => 1, 'meine' => 1, 'hilfe' => 1,
            ],
            'nl' => [
                'het' => 2, 'niet' => 2, 'ik' => 2, 'wat' => 2, 'hoe' => 2, 'waar' => 2,
                'wanneer' => 2, 'waarom' => 2, 'alstublieft' => 2, 'dank' => 2,
                'de' => 1, 'een' => 1, 'en' => 1, 'is' => 1, 'jij' => 1, 'u' => 1, 'wij' => 1,
                'met' => 1, 'voor' => 1, 'mijn' => 1, 'heb' => 1,
            ],
            'pl' => [
                'jest' => 2, 'nie' => 2, 'że' => 2, 'się' => 2, 'jak' => 2, 'gdzie' => 2,
                'kiedy' => 2, 'dlaczego' => 2, 'kto' => 2, 'dziękuję' => 2, 'proszę' => 2,
                'potrzebuję' => 2, 'i' => 1, 'w' => 1, 'to' => 1, 'na' => 1, 'pomoc' => 1, 'mam' => 1,
            ],
            'tr' => [
                've' => 2, 'bir' => 2, 'nasıl' => 2, 'nerede' => 2, 'neden' => 2, 'kim' => 2,
                'merhaba' => 2, 'teşekkür' => 2, 'istiyorum' => 2, 'lütfen' => 2,
                'bu' => 1, 'şu' => 1, 'ne' => 1, 'ben' => 1, 'sen' => 1, 'için' => 1, 'yardım' => 1,
            ],
            'vi' => [
                'và' => 2, 'là' => 2, 'của' => 2, 'không' => 2, 'tôi' => 2, 'bạn' => 2, 'gì' => 2,
                'đâu' => 2, 'cảm' => 2, 'ơn' => 2, 'như' => 1, 'thế' => 1, 'nào' => 1, 'ở' => 1,
                'khi' => 1, 'tại' => 1, 'sao' => 1, 'ai' => 1, 'xin' => 1, 'chào' => 1, 'giúp' => 1, 'cần' => 1,
            ],
            'tl' => [
                'ang' => 2, 'ng' => 2, 'mga' => 2, 'ay' => 2, 'ako' => 2, 'ikaw' => 2,
                'paano' => 2, 'saan' => 2, 'kailan' => 2, 'bakit' => 2, 'sino' => 2,
                'salamat' => 2, 'kumusta' => 2,
                'sa' => 1, 'siya' => 1, 'kami' => 1, 'kayo' => 1, 'ano' => 1, 'tulong' => 1,
            ],
            'sv' => [
                'och' => 2, 'är' => 2, 'jag' => 2, 'du' => 2, 'vad' => 2, 'hur' => 2, 'när' => 2,
                'varför' => 2, 'tack' => 2, 'hej' => 2, 'behöver' => 2,
                'att' => 1, 'var' => 1, 'kan' => 1, 'hjälp' => 1,
            ],
            'fi' => [
                'ja' => 2, 'on' => 2, 'ei' => 2, 'minä' => 2, 'sinä' => 2, 'mitä' => 2,
                'missä' => 2, 'milloin' => 2, 'miksi' => 2, 'kiitos' => 2, 'hei' => 2, 'tarvitsen' => 2,
                'voitko' => 2, 'apua' => 1,
            ],
            'da' => [
                'og' => 2, 'er' => 2, 'jeg' => 2, 'du' => 2, 'hvad' => 2, 'hvordan' => 2, 'hvor' => 2,
                'hvornår' => 2, 'hvorfor' => 2, 'tak' => 2, 'hej' => 2, 'kan' => 1, 'hjælp' => 1,
            ],
            'no' => [
                'og' => 2, 'er' => 2, 'jeg' => 2, 'du' => 2, 'hva' => 2, 'hvordan' => 2, 'hvor' => 2,
                'når' => 2, 'hvorfor' => 2, 'takk' => 2, 'hei' => 2, 'kan' => 1, 'hjelp' => 1,
            ],
            'cs' => [
                'je' => 2, 'není' => 2, 'jak' => 2, 'kde' => 2, 'kdy' => 2, 'proč' => 2, 'kdo' => 2,
                'děkuji' => 2, 'prosím' => 2, 'potřebuji' => 2, 'a' => 1, 'pomoc' => 1,
            ],
            'hu' => [
                'és' => 2, 'van' => 2, 'nem' => 2, 'én' => 2, 'te' => 2, 'mi' => 2, 'hogy' => 2,
                'hol' => 2, 'mikor' => 2, 'miért' => 2, 'köszönöm' => 2, 'kérlek' => 2, 'segítség' => 1,
            ],
            'ro' => [
                'și' => 2, 'este' => 2, 'nu' => 2, 'eu' => 2, 'ce' => 2, 'cum' => 2, 'unde' => 2,
                'când' => 2, 'mulțumesc' => 2, 'rog' => 2, 'tu' => 1, 'ajutor' => 1,
            ],
        ];
    }
}

if (!function_exists('detectLanguageScriptMap')) {
    /**
     * Skrip Unicode yang langsung menentukan bahasa (non-Latin).
     *
     * @return array<string,string> nama skrip PCRE => kode bahasa
     */
    function detectLanguageScriptMap(): array {
        return [
            'Arabic' => 'ar', 'Hebrew' => 'he', 'Cyrillic' => 'ru', 'Greek' => 'el',
            'Devanagari' => 'hi', 'Bengali' => 'bn', 'Tamil' => 'ta', 'Telugu' => 'te',
            'Kannada' => 'kn', 'Malayalam' => 'ml', 'Gujarati' => 'gu', 'Gurmukhi' => 'pa',
            'Thai' => 'th', 'Lao' => 'lo', 'Khmer' => 'km', 'Myanmar' => 'my',
            'Sinhala' => 'si', 'Georgian' => 'ka', 'Armenian' => 'hy',
            'Hangul' => 'ko', 'Hiragana' => 'ja', 'Katakana' => 'ja', 'Han' => 'zh',
        ];
    }
}

if (!function_exists('detectTextLanguageScores')) {
    /**
     * Skor bahasa teks: skrip non-Latin lebih dulu, lalu profil kata fungsi
     * bahasa Latin. Skor tinggi bukan berarti terjemahan tersedia; lihat
     * getSupportedLangs() untuk bahasa balasan yang didukung.
     *
     * @return array<string,int> kode bahasa => skor, terurut menurun
     */
    function detectTextLanguageScores(string $text): array {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $scores = [];

        // 1. Skrip non-Latin: hanya dipindai jika ada karakter non-ASCII.
        if (preg_match('/[^\x00-\x7F]/u', $text)) {
            $scriptCounts = [];
            foreach (detectLanguageScriptMap() as $script => $code) {
                $count = preg_match_all('/\p{' . $script . '}/u', $text);
                if ($count) {
                    $scriptCounts[$code] = ($scriptCounts[$code] ?? 0) + $count;
                }
            }
            if (!empty($scriptCounts)) {
                // Teks Jepang memakai Han + Kana; jika ada kana, Han dihitung Jepang.
                if (($scriptCounts['ja'] ?? 0) > 0 && isset($scriptCounts['zh'])) {
                    $scriptCounts['ja'] += $scriptCounts['zh'];
                    unset($scriptCounts['zh']);
                }
                arsort($scriptCounts);
                $topScript = (string)array_key_first($scriptCounts);
                $topCount = (int)$scriptCounts[$topScript];
                $letters = preg_match_all('/\p{L}/u', $text) ?: 0;

                // Skrip harus mendominasi teks (atau teksnya sangat pendek) agar
                // kutipan asing di tengah kalimat Latin tidak menang.
                $dominant = $topCount >= 2 && $topCount >= max(1, $letters) * 0.2;
                $short = $topCount >= 1 && $letters <= 4;
                if ($dominant || $short) {
                    // Skala x2 agar satu karakter skrip pun melewati ambang 2.
                    foreach ($scriptCounts as $code => $count) {
                        $scriptCounts[$code] = $count * 2;
                    }
                    return $scriptCounts;
                }
            }
        }

        // 2. Profil kata fungsi bahasa Latin.
        static $index = null;
        if ($index === null) {
            $index = [];
            foreach (detectLanguageProfiles() as $code => $words) {
                foreach ($words as $word => $weight) {
                    $index[$word][$code] = $weight;
                }
            }
        }

        preg_match_all('/[\p{Latin}\p{M}]+/u', mb_strtolower($text), $matches);
        foreach ($matches[0] as $token) {
            if (!isset($index[$token])) {
                continue;
            }
            foreach ($index[$token] as $code => $weight) {
                $scores[$code] = ($scores[$code] ?? 0) + $weight;
            }
        }

        arsort($scores);
        return $scores;
    }
}

if (!function_exists('detectTextLanguage')) {
    /**
     * Deteksi bahasa teks secara luas: skrip Unicode (Arab, Han, Hangul, ...)
     * dan profil kata fungsi bahasa Latin (id, en, jv, su, ms, es, fr, de, ...).
     * Mengembalikan kode ISO 639-1 atau null bila sinyal tidak cukup.
     * Deteksi tidak membatasi bahasa balasan: bahasa yang tersedia untuk
     * balasan tetap ditentukan getSupportedLangs().
     */
    function detectTextLanguage(string $text): ?string {
        $scores = detectTextLanguageScores($text);
        if (empty($scores)) {
            return null;
        }
        $codes = array_keys($scores);
        $best = (string)$codes[0];
        $bestScore = (int)$scores[$best];
        $second = isset($codes[1]) ? (int)$scores[$codes[1]] : 0;

        // Ambang 2 dan selisih ketat: satu kata pendukung atau skor imbang
        // tidak cukup untuk menyimpulkan bahasa.
        return ($bestScore >= 2 && $bestScore > $second) ? $best : null;
    }
}

if (!function_exists('i18nJs')) {
    /**
     * Ekspor sebagian kamus ke JavaScript sebagai objek literal yang aman.
     *
     * const i18n = <?= i18nJs(['save' => 'save', 'del' => 'delete']) ?>;
     */
    function i18nJs(array $keys): string {
        $map = [];
        foreach ($keys as $alias => $key) {
            $map[$alias] = __t($key);
        }
        return json_encode($map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?: '{}';
    }
}

if (!function_exists('i18nDayNames')) {
    /**
     * Nama hari terjemahan, dipetakan dari nama Inggris keluaran date('l').
     * $lang opsional untuk memformat dalam bahasa tertentu tanpa mengubah bahasa aktif.
     */
    function i18nDayNames(?string $lang = null): array {
        $tr = static function (string $key) use ($lang): string {
            return $lang !== null ? __tLang($key, $lang) : __t($key);
        };
        return [
            'Sunday' => $tr('date.day.sunday'),
            'Monday' => $tr('date.day.monday'),
            'Tuesday' => $tr('date.day.tuesday'),
            'Wednesday' => $tr('date.day.wednesday'),
            'Thursday' => $tr('date.day.thursday'),
            'Friday' => $tr('date.day.friday'),
            'Saturday' => $tr('date.day.saturday'),
        ];
    }
}

if (!function_exists('i18nMonthNames')) {
    /**
     * Nama bulan terjemahan (1 = Januari .. 12 = Desember).
     * $lang opsional untuk memformat dalam bahasa tertentu tanpa mengubah bahasa aktif.
     */
    function i18nMonthNames(?string $lang = null): array {
        $tr = static function (string $key) use ($lang): string {
            return $lang !== null ? __tLang($key, $lang) : __t($key);
        };
        return [
            1 => $tr('date.month.january'), 2 => $tr('date.month.february'),
            3 => $tr('date.month.march'), 4 => $tr('date.month.april'),
            5 => $tr('date.month.may'), 6 => $tr('date.month.june'),
            7 => $tr('date.month.july'), 8 => $tr('date.month.august'),
            9 => $tr('date.month.september'), 10 => $tr('date.month.october'),
            11 => $tr('date.month.november'), 12 => $tr('date.month.december'),
        ];
    }
}

if (!function_exists('i18nMonthShortNames')) {
    /**
     * Nama bulan versi pendek (1 = Jan .. 12 = Des), mengikuti bahasa aktif
     * atau bahasa eksplisit bila $lang diberikan.
     */
    function i18nMonthShortNames(?string $lang = null): array {
        $tr = static function (string $key) use ($lang): string {
            return $lang !== null ? __tLang($key, $lang) : __t($key);
        };
        return [
            1 => $tr('date.month_short.january'), 2 => $tr('date.month_short.february'),
            3 => $tr('date.month_short.march'), 4 => $tr('date.month_short.april'),
            5 => $tr('date.month_short.may'), 6 => $tr('date.month_short.june'),
            7 => $tr('date.month_short.july'), 8 => $tr('date.month_short.august'),
            9 => $tr('date.month_short.september'), 10 => $tr('date.month_short.october'),
            11 => $tr('date.month_short.november'), 12 => $tr('date.month_short.december'),
        ];
    }
}

if (!function_exists('formatI18nDate')) {
    /**
     * Format tanggal sesuai bahasa aktif.
     * $style: 'full' (Senin, 21 Desember 2026), 'medium' (21 Des 2026), 'short' (21/12/2026).
     */
    function formatI18nDate(string|int|null $date, string $style = 'full'): string {
        if ($date === null || $date === '') {
            return '-';
        }
        $ts = is_int($date) ? $date : strtotime($date);
        if ($ts === false) {
            return (string) $date;
        }
        $day = i18nDayNames()[date('l', $ts)] ?? date('l', $ts);
        $month = i18nMonthNames()[(int) date('n', $ts)] ?? date('F', $ts);
        return match ($style) {
            'medium' => date('j', $ts) . ' ' . (i18nMonthShortNames()[(int) date('n', $ts)] ?? mb_substr($month, 0, 3)) . ' ' . date('Y', $ts),
            'short' => date('d/m/Y', $ts),
            default => $day . ', ' . date('j', $ts) . ' ' . $month . ' ' . date('Y', $ts),
        };
    }
}
