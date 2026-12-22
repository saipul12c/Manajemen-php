<?php

namespace Sentinel\NLP;

class CognitiveEquilibrium
{
    /**
     * Tipe Distorsi Kognitif yang Ditangani oleh Protokol Keseimbangan
     */
    public const TYPE_PERSONAL_CATASTROPHIZING = 'personal_catastrophizing'; // "Saya sangat bodoh dan masa depan saya hancur..."
    public const TYPE_EMOTIONAL_CONSPIRACY     = 'emotional_conspiracy';     // "Semua vaksin itu racun pembunuh massal..."
    public const TYPE_SOCIAL_OVERGENERALIZATION= 'social_overgeneralization';// "Semua orang membenci saya..."

    /**
     * Evaluasi apakah input memuat perpaduan antara gejolak emosi kuat dan distorsi asumsi faktual.
     * Mengaktifkan Protokol Keseimbangan Kognitif 3-Tahap:
     * 1. Validasi Afektif (Affective Validation)
     * 2. Pemisahan Kognitif (Gentle Cognitive Decoupling)
     * 3. Penuntun Logika Faktual & Rekonstruksi Rasional (Factual Grounding)
     */
    public static function evaluate(string $userInput, array $sentimentAnalysis, ?string $lang = null): ?array
    {
        $clean = mb_strtolower(trim($userInput), 'UTF-8');
        $lang = $lang ?? detectTextLanguage($userInput) ?? getCurrentLang();
        $emotion = $sentimentAnalysis['primary_emotion'] ?? EmotionalIntelligence::EMOTION_NEUTRAL;

        // Jangan aktifkan jika input adalah pertanyaan sains murni atau komputasi matematika
        if (MathSolver::isMathQuery($userInput) || preg_match('/\b(?:hitung|berapa\s+hasil|\d+\s*[\+\-\*\/]\s*\d+)\b/ui', $clean)) {
            return null;
        }

        // ========================================================
        // KATEGORI 1: Distorsi Katastrofik Pribadi (Self-Deprecation)
        // ========================================================
        if (preg_match('/\b(?:saya\s+(?:sangat\s+)?(?:bodoh|tidak\s+berguna|pecundang|sampah|gagal\s+total)|masa\s+depan\s+saya\s+(?:hancur|suram|musnah|rusak)|pasti\s+gagal\s+selamanya|tidak\s+ada\s+artinya\s+lagi)\b/ui', $clean) &&
            preg_match('/\b(?:karena|gara|setelah|akibat)\s+(?:gagal|nilai|ujian|tes|ditolak|skripsi|pekerjaan)\b/ui', $clean)) {

            $thought = "Mendeteksi distorsi katastrofik pribadi (Personal Catastrophizing). Mengaktifkan Protokol Keseimbangan Kognitif: memvalidasi kepedihan emosional kegagalan, memisahkan peristiwa dari identitas diri, dan menuntun ke wawasan rasional.";

            $reply = __tLang('ai.engine.equilibrium.personal', $lang);

            return [
                'type'       => self::TYPE_PERSONAL_CATASTROPHIZING,
                'thought'    => $thought,
                'reply'      => $reply,
                'confidence' => 0.96
            ];
        }

        // ========================================================
        // KATEGORI 2: Distorsi Emosional Konspiratif Ekstrem (Kesehatan/Faktual)
        // ========================================================
        if (preg_match('/\b(?:semua\s+vaksin|vaksinasi)\s+(?:itu\s+)?(?:racun|konspirasi\s+pembunuhan|alat\s+pembunuh|mematikan|sengaja\s+membunuh)\b/ui', $clean) ||
            preg_match('/\b(?:semua\s+dokter|rumah\s+sakit)\s+sengaja\s+(?:membunuh|menghabisi)\s+pasien\b/ui', $clean)) {

            $thought = "Mendeteksi klaim faktual ekstrem yang dipicu kecemasan/kemarahan (Emotional Conspiracy). Mengaktifkan Protokol Keseimbangan Kognitif: memvalidasi kecemasan kesehatan tanpa membenarkan premis keliru, lalu menyajikan data ilmiah objektif secara terhormat.";

            $reply = __tLang('ai.engine.equilibrium.conspiracy', $lang);

            return [
                'type'       => self::TYPE_EMOTIONAL_CONSPIRACY,
                'thought'    => $thought,
                'reply'      => $reply,
                'confidence' => 0.95
            ];
        }

        // ========================================================
        // KATEGORI 3: Overgeneralisasi Paranoia Sosial
        // ========================================================
        if (preg_match('/\b(?:semua\s+orang|seluruh\s+dunia)\s+(?:membenci\s+saya|menjauhi\s+saya|ingin\s+menghancurkan\s+saya|jahat\s+semua)\b/ui', $clean)) {
            $thought = "Mendeteksi overgeneralisasi isolasi sosial ekstrem (Social Overgeneralization). Mengaktifkan Protokol Keseimbangan: memvalidasi kesepian dan rasa tersakiti, lalu membatasi lingkup distorsi pikiran.";

            $reply = __tLang('ai.engine.equilibrium.social', $lang);

            return [
                'type'       => self::TYPE_SOCIAL_OVERGENERALIZATION,
                'thought'    => $thought,
                'reply'      => $reply,
                'confidence' => 0.95
            ];
        }

        return null;
    }
}

