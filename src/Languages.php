<?php

namespace StreamsSro\Gaston;

/**
 * Constants mirrored from the Gaston API.
 *
 * These are kept in sync with the server so the client can validate input
 * locally before issuing a request.
 */
final class Languages
{
    /**
     * Languages accepted by the transcription endpoints (Whisper language codes).
     *
     * @var string[]
     */
    const SUPPORTED = array(
        'af', 'am', 'ar', 'as', 'az', 'ba', 'be', 'bg', 'bn', 'bo', 'br', 'bs', 'ca', 'cs', 'cy', 'da', 'de',
        'el', 'en', 'es', 'et', 'eu', 'fa', 'fi', 'fo', 'fr', 'ga', 'gl', 'gu', 'ha', 'haw', 'he', 'hi', 'hr', 'ht',
        'hu', 'hy', 'id', 'is', 'it', 'ja', 'jw', 'ka', 'kk', 'km', 'kn', 'ko', 'la', 'lb', 'ln', 'lo', 'lt',
        'lv', 'mg', 'mi', 'mk', 'ml', 'mn', 'mr', 'ms', 'mt', 'my', 'ne', 'nl', 'nn', 'no', 'oc', 'pa', 'pl',
        'ps', 'pt', 'ro', 'ru', 'sa', 'sd', 'si', 'sk', 'sl', 'sn', 'so', 'sq', 'sr', 'su', 'sv', 'sw', 'ta',
        'te', 'tg', 'th', 'tk', 'tl', 'tr', 'tt', 'uk', 'ur', 'uz', 'vi', 'yi', 'yo', 'zh', 'yue',
    );

    /**
     * Languages the translation endpoint can translate into (short code => FLORES code).
     *
     * @var array<string, string>
     */
    const TRANSLATION_OPTIONS = array(
        'en' => 'eng_Latn', 'de' => 'deu_Latn', 'es' => 'spa_Latn', 'pl' => 'pol_Latn', 'hu' => 'hun_Latn',
        'cs' => 'ces_Latn', 'sk' => 'slk_Latn', 'uk' => 'ukr_Cyrl', 'bg' => 'bul_Cyrl', 'hr' => 'hrv_Latn',
        'da' => 'dan_Latn', 'nl' => 'nld_Latn', 'et' => 'est_Latn', 'fi' => 'fin_Latn', 'fr' => 'fra_Latn',
        'el' => 'ell_Grek', 'it' => 'ita_Latn', 'lv' => 'lav_Latn', 'lt' => 'lit_Latn', 'mt' => 'mlt_Latn',
        'pt' => 'por_Latn', 'ro' => 'ron_Latn', 'sl' => 'slv_Latn', 'sv' => 'swe_Latn', 'zh' => 'zho_Hans',
        'ar' => 'arb_Arab', 'hi' => 'hin_Deva', 'ja' => 'jpn_Jpan', 'id' => 'ind_Latn', 'is' => 'isl_Latn',
        'he' => 'heb_Hebr', 'kk' => 'kaz_Cyrl', 'ko' => 'kor_Hang', 'lb' => 'ltz_Latn', 'mk' => 'mkd_Cyrl',
        'tr' => 'tur_Latn', 'vi' => 'vie_Latn', 'bn' => 'ben_Beng', 'be' => 'bel_Cyrl', 'ka' => 'kat_Geor',
        'fa' => 'pes_Arab', 'ur' => 'urd_Arab', 'te' => 'tel_Telu', 'ru' => 'rus_Cyrl',
    );

    /**
     * Formats accepted by {@see GastonClient::exportMedia()}. "text_timestamps"
     * is plain text with a timestamp before each sentence; "audio" returns the
     * media file itself (or a finished dubbed track for the language). On the
     * free plan, "audio" is not available for files added in the Gaston web app.
     *
     * @var string[]
     */
    const EXPORT_FORMATS = array('text', 'text_timestamps', 'csv', 'srt', 'audio');

    /** Possible values of Media::$state. */
    const STATE_PENDING = 'pending';
    const STATE_UPLOADED = 'uploaded';
    const STATE_TRANSCRIBED = 'transcribed';

    /** Possible values of Media::$origin. */
    const ORIGIN_UPLOADED = 'up';
    const ORIGIN_YOUTUBE = 'yt';
    const ORIGIN_WEB = 'web';

    /** Possible values of Digest::$digestState. */
    const DIGEST_STATE_PENDING = 'pending';
    const DIGEST_STATE_GENERATING = 'generating';
    const DIGEST_STATE_READY = 'ready';
    const DIGEST_STATE_ERROR = 'error';

    /** Levels of detail accepted by {@see GastonClient::createDigest()}. */
    const DIGEST_DETAIL_BRIEF = 'brief';
    const DIGEST_DETAIL_DETAILED = 'detailed';

    /** @var string[] */
    const DIGEST_DETAILS = array(self::DIGEST_DETAIL_BRIEF, self::DIGEST_DETAIL_DETAILED);

    /** Possible values of Source::$type. */
    const SOURCE_TYPE_USER = 'user';
    const SOURCE_TYPE_YOUTUBE = 'youtube';
    const SOURCE_TYPE_WEB = 'web';

    /** Possible values of SourceDownload::$state. */
    const SOURCE_DOWNLOAD_STATE_PENDING = 'pending';
    const SOURCE_DOWNLOAD_STATE_DOWNLOADING = 'downloading';
    const SOURCE_DOWNLOAD_STATE_FINISHED = 'finished';
    const SOURCE_DOWNLOAD_STATE_ERROR = 'error';

    private function __construct()
    {
    }

    /**
     * Languages available as translation targets.
     *
     * @return string[]
     */
    public static function translationLanguages()
    {
        return array_keys(self::TRANSLATION_OPTIONS);
    }

    /**
     * @param string $lang
     * @return bool
     */
    public static function isSupported($lang)
    {
        return in_array($lang, self::SUPPORTED, true);
    }

    /**
     * @param string $lang
     * @return bool
     */
    public static function isTranslationTarget($lang)
    {
        return isset(self::TRANSLATION_OPTIONS[$lang]);
    }
}