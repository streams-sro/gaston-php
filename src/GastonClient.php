<?php

namespace StreamsSro\Gaston;

use StreamsSro\Gaston\Exception\AuthenticationException;
use StreamsSro\Gaston\Exception\BadRequestException;
use StreamsSro\Gaston\Exception\ConflictException;
use StreamsSro\Gaston\Exception\ExternalServiceException;
use StreamsSro\Gaston\Exception\GastonApiException;
use StreamsSro\Gaston\Exception\GastonException;
use StreamsSro\Gaston\Exception\NotFoundException;
use StreamsSro\Gaston\Exception\RateLimitException;
use StreamsSro\Gaston\Http\CurlHttpClient;
use StreamsSro\Gaston\Http\HttpClientInterface;
use StreamsSro\Gaston\Http\Response;
use StreamsSro\Gaston\Http\StreamingHttpClientInterface;
use StreamsSro\Gaston\Http\UploadFile;
use StreamsSro\Gaston\Model\AlignTranslationResult;
use StreamsSro\Gaston\Model\Digest;
use StreamsSro\Gaston\Model\Directory;
use StreamsSro\Gaston\Model\Media;
use StreamsSro\Gaston\Model\MediaExport;
use StreamsSro\Gaston\Model\MediaList;
use StreamsSro\Gaston\Model\SearchResults;
use StreamsSro\Gaston\Model\SourceDownload;
use StreamsSro\Gaston\Model\SourceList;
use StreamsSro\Gaston\Model\SourceResult;
use StreamsSro\Gaston\Model\TranscribeResult;
use StreamsSro\Gaston\Model\TranslateResult;
use StreamsSro\Gaston\Model\User;

/**
 * A client for the Gaston transcription/translation/search API.
 *
 * Example:
 *
 *     $client = new GastonClient('gapi-...');
 *     $me = $client->me();
 *     echo $me->email, ' ', $me->usage->filesLeft;
 */
class GastonClient
{
    const BASE_URL = 'https://api.gaston.live';

    /** Quick metadata calls. */
    const DEFAULT_TIMEOUT = 30.0;

    /**
     * Endpoints that upload a file or fetch a remote URL can legitimately take
     * minutes, so they get a much more generous read timeout by default.
     */
    const DEFAULT_UPLOAD_TIMEOUT = 600.0;

    const DEFAULT_CONNECT_TIMEOUT = 10.0;

    /** Undocumented escape hatch for development/testing only. */
    const BASE_URL_OVERRIDE_ENV = 'GASTON_API_URL_OVERRIDE';

    /** @var string */
    private $token;

    /** @var string */
    private $baseUrl;

    /** @var float */
    private $timeout;

    /** @var float */
    private $uploadTimeout;

    /** @var float */
    private $connectTimeout;

    /** @var HttpClientInterface */
    private $http;

    /** @var array<int, string> */
    private static $statusExceptions = array(
        400 => BadRequestException::class,
        403 => AuthenticationException::class,
        404 => NotFoundException::class,
        409 => ConflictException::class,
        429 => RateLimitException::class,
        502 => ExternalServiceException::class,
    );

    /**
     * @param string|null              $token          API token (the "gapi-..." token issued by the
     *                                                  platform). Falls back to the GASTON_API_TOKEN
     *                                                  environment variable.
     * @param float                    $timeout        Timeout for ordinary requests, in seconds
     *                                                  (0 = wait indefinitely). Defaults to 30s.
     * @param float                    $uploadTimeout  Timeout for the file-upload endpoint
     *                                                  (transcribe), in seconds. Defaults to 600s.
     * @param float                    $connectTimeout Connection timeout, in seconds. Defaults to 10s.
     * @param HttpClientInterface|null $httpClient     Optional transport override.
     *
     * @throws GastonException if no token is available.
     */
    public function __construct(
        $token = null,
        float $timeout = self::DEFAULT_TIMEOUT,
        float $uploadTimeout = self::DEFAULT_UPLOAD_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        $httpClient = null
    ) {
        if ($token === null || $token === '') {
            $token = getenv('GASTON_API_TOKEN');
        }
        if ($token === false || $token === null || $token === '') {
            throw new GastonException(
                'An API token is required (pass it to the constructor or set GASTON_API_TOKEN).'
            );
        }

        $override = getenv(self::BASE_URL_OVERRIDE_ENV);
        $baseUrl = ($override !== false && $override !== '') ? $override : self::BASE_URL;

        $this->token = $token;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->uploadTimeout = $uploadTimeout;
        $this->connectTimeout = $connectTimeout;
        if ($httpClient !== null && !$httpClient instanceof HttpClientInterface) {
            throw new GastonException('$httpClient must implement ' . HttpClientInterface::class . '.');
        }
        $this->http = $httpClient !== null ? $httpClient : new CurlHttpClient();
    }

    // -- user ------------------------------------------------------------

    /**
     * Return the authenticated user and remaining usage.
     *
     * @return User
     */
    public function me(): User
    {
        return User::fromArray($this->request('GET', '/user/me'));
    }

    // -- media -----------------------------------------------------------

    /**
     * List media in the library, paginated.
     *
     * @param int      $page  1-based page number.
     * @param int|null $dirId Restrict to a directory (null for the root listing).
     * @return MediaList
     */
    public function listMedia(int $page = 1, $dirId = null): MediaList
    {
        return MediaList::fromArray(
            $this->request('GET', '/media/list', array('page' => $page, 'dir_id' => $dirId))
        );
    }

    /**
     * Fetch a single media item including its sentences.
     *
     * On the free plan, only the first 30 minutes of the transcript are returned
     * for longer files added in the Gaston web app; check {@see Media::$truncated}.
     * Files added through the API are not limited.
     *
     * @param string      $mediaId The public media id (uid).
     * @param string|null $lang    Return sentences in this language (defaults to the original).
     * @return Media
     */
    public function getMedia(string $mediaId, $lang = null): Media
    {
        return Media::fromArray(
            $this->request('GET', '/media', array('media_id' => $mediaId, 'lang' => $lang))
        );
    }

    /**
     * Move a media item into a directory (dirId = null for root).
     *
     * @param string   $mediaId
     * @param int|null $dirId
     * @return Media
     */
    public function moveMedia(string $mediaId, $dirId = null): Media
    {
        return Media::fromArray(
            $this->request('PATCH', '/media', array('media_id' => $mediaId, 'dir_id' => $dirId))
        );
    }

    /**
     * Delete a media item from the library. Returns true on success.
     *
     * @param string $mediaId The public media id (uid).
     * @return bool
     *
     * @throws NotFoundException if the media is not in your library.
     * @throws ConflictException if the media is still being processed (e.g. still downloading
     *                           or transcribing); retry once it has finished.
     */
    public function deleteMedia(string $mediaId): bool
    {
        $data = $this->request('DELETE', '/media', array('media_id' => $mediaId));
        if (is_array($data)) {
            return !empty($data['result']);
        }
        return (bool) $data;
    }

    /**
     * Upload a media file and queue it for transcription.
     *
     * @param string|resource $file    Path to a file, or an open (binary) stream resource.
     * @param string|null     $lang    Source language hint (see {@see Languages::SUPPORTED}). If
     *                                 omitted the language is auto-detected.
     * @param int|null        $dirId   Directory to place the media into.
     * @param string|null     $title   Display title (defaults to the file name).
     * @param float           $timeout Override the client's upload timeout for this call, in
     *                                 seconds. -1 uses the configured upload timeout; 0 waits
     *                                 indefinitely.
     * @return TranscribeResult
     *
     * @throws BadRequestException if $lang is not a supported language.
     * @throws NotFoundException   if $dirId does not refer to an existing directory.
     * @throws GastonException     if $file cannot be read.
     */
    public function transcribe($file, $lang = null, $dirId = null, $title = null, float $timeout = -1.0): TranscribeResult
    {
        $this->assertSupportedLanguage($lang);

        $upload = $this->buildUpload($file);
        $params = array('lang' => $lang, 'dir_id' => $dirId, 'title' => $title);
        $effectiveTimeout = ($timeout < 0) ? $this->uploadTimeout : $timeout;

        $data = $this->request('POST', '/media/transcribe', $params, $upload, $effectiveTimeout);
        return TranscribeResult::fromArray($data);
    }

    /**
     * Queue transcription of a remote media URL (YouTube or web).
     *
     * @param string      $url   The media URL to download and transcribe.
     * @param string|null $lang  Source language hint (see {@see Languages::SUPPORTED}).
     * @param int|null    $dirId Directory to place the media into.
     * @return TranscribeResult
     *
     * @throws BadRequestException      if $lang is not a supported language, or the URL is
     *                                  unsupported/private.
     * @throws ExternalServiceException if fetching the URL or downloading the video fails
     *                                  upstream (e.g. YouTube retries exhausted).
     */
    public function transcribeUrl(string $url, $lang = null, $dirId = null): TranscribeResult
    {
        $this->assertSupportedLanguage($lang);
        $data = $this->request(
            'POST',
            '/media/transcribe-url',
            array('url' => $url, 'lang' => $lang, 'dir_id' => $dirId)
        );
        return TranscribeResult::fromArray($data);
    }

    /**
     * Queue a translation of a transcribed media into $targetLang.
     *
     * @param string $mediaId    The public media id.
     * @param string $targetLang Target language short code (see {@see Languages::translationLanguages()}).
     * @return TranslateResult
     *
     * @throws BadRequestException if $targetLang is not a supported translation target.
     */
    public function translate(string $mediaId, string $targetLang): TranslateResult
    {
        $targetLang = strtolower(trim($targetLang));
        if (!Languages::isTranslationTarget($targetLang)) {
            throw new BadRequestException(
                "Language '" . $targetLang . "' is not a supported translation target.",
                null,
                Languages::translationLanguages()
            );
        }
        $data = $this->request(
            'PATCH',
            '/media/translate',
            array('media_id' => $mediaId, 'target_lang' => $targetLang)
        );
        return TranslateResult::fromArray($data);
    }

    /**
     * Queue word-level alignment of a translation against source timestamps.
     *
     * Produces per-word start/end times for $targetLang (for karaoke-style
     * playback), based on the source-language WhisperX timestamps.
     *
     * @param string    $mediaId    The public media id.
     * @param string    $targetLang Target language short code; must already be fully
     *                              translated (available_languages[$targetLang] == 100) or the
     *                              API returns a 400.
     * @param bool|null $clamp      Force non-decreasing timestamps across a sentence. If
     *                              omitted, the worker uses its own default.
     * @return AlignTranslationResult
     *
     * @throws BadRequestException if $targetLang is not a supported translation target.
     */
    public function alignTranslation(string $mediaId, string $targetLang, $clamp = null): AlignTranslationResult
    {
        $targetLang = strtolower(trim($targetLang));
        if (!Languages::isTranslationTarget($targetLang)) {
            throw new BadRequestException(
                "Language '" . $targetLang . "' is not a supported translation target.",
                null,
                Languages::translationLanguages()
            );
        }
        $data = $this->request(
            'PATCH',
            '/media/align-translation',
            array('media_id' => $mediaId, 'target_lang' => $targetLang, 'clamp' => $clamp)
        );
        return AlignTranslationResult::fromArray($data);
    }

    /**
     * Queue speaker diarization for a (translated) media in $lang.
     *
     * @param string   $mediaId  The public media id.
     * @param string   $lang     Language of the transcript to diarize (must be fully translated first).
     * @param int|null $speakers Optional expected number of speakers.
     * @return TranscribeResult
     */
    public function diarize(string $mediaId, string $lang, $speakers = null): TranscribeResult
    {
        $data = $this->request(
            'PATCH',
            '/media/diarize',
            array('media_id' => $mediaId, 'lang' => $lang, 'speakers' => $speakers)
        );
        return TranscribeResult::fromArray($data);
    }

    /**
     * Export a media item's transcript (or audio) as a file, in memory.
     *
     * For large audio files prefer {@see exportMediaToFile()}, which streams to
     * disk instead of holding the whole file in memory.
     *
     * @param string      $mediaId          The public media id.
     * @param string      $format           One of {@see Languages::EXPORT_FORMATS}: "text",
     *                                      "text_timestamps", "csv", "srt" or "audio". For files added
     *                                      in the Gaston web app, exporting audio, or any media longer
     *                                      than 30 minutes, requires a paid plan. Files added through
     *                                      the API do not have this limit.
     * @param string|null $lang             Language of the transcript to export (defaults to the
     *                                      original). For "audio", a finished dubbed track in this
     *                                      language is returned if one exists.
     * @param int         $maxWordsPerBlock "srt" only: split sentences into subtitle blocks of at
     *                                      most this many words (0 keeps whole sentences).
     * @param bool        $includeSpeakers  "srt" only: prefix subtitles with speaker names
     *                                      (requires diarization).
     * @param float       $timeout          Override the timeout for this call, in seconds. -1 uses
     *                                      the upload timeout for "audio" and the ordinary timeout
     *                                      otherwise; 0 waits indefinitely.
     * @return MediaExport The file content plus the filename and content type sent by the server.
     *
     * @throws BadRequestException     if $format is not supported or $maxWordsPerBlock is negative.
     * @throws AuthenticationException if the export requires a paid plan (only files added in the
     *                                 Gaston web app).
     * @throws NotFoundException       if the media or its transcript does not exist.
     */
    public function exportMedia(
        string $mediaId,
        string $format,
        $lang = null,
        int $maxWordsPerBlock = 0,
        bool $includeSpeakers = false,
        float $timeout = -1.0
    ): MediaExport {
        list($url, $effectiveTimeout) = $this->prepareExport(
            $mediaId, $format, $lang, $maxWordsPerBlock, $includeSpeakers, $timeout
        );
        $response = $this->http->send(
            'GET', $url, $this->authHeaders(), null, $effectiveTimeout, $this->connectTimeout
        );
        $this->assertExportSucceeded($response);

        return new MediaExport(
            $response->body,
            self::filenameFromDisposition($response->getHeader('Content-Disposition')),
            $response->getHeader('Content-Type')
        );
    }

    /**
     * Export a media item and stream it straight to $path.
     *
     * Takes the same arguments as {@see exportMedia()}. If $path is an existing
     * directory, the file is written inside it using the filename suggested by
     * the server. The download goes to a temporary file next to the target
     * first, so a failed export never leaves a partial or empty file behind.
     *
     * @param string      $mediaId
     * @param string      $path             Target file path, or an existing directory.
     * @param string      $format
     * @param string|null $lang
     * @param int         $maxWordsPerBlock
     * @param bool        $includeSpeakers
     * @param float       $timeout
     * @return string The path the file was written to.
     *
     * @throws BadRequestException     if $format is not supported or $maxWordsPerBlock is negative.
     * @throws AuthenticationException if the export requires a paid plan (only files added in the
     *                                 Gaston web app).
     * @throws NotFoundException       if the media or its transcript does not exist.
     * @throws GastonException         if the file cannot be written.
     */
    public function exportMediaToFile(
        string $mediaId,
        string $path,
        string $format,
        $lang = null,
        int $maxWordsPerBlock = 0,
        bool $includeSpeakers = false,
        float $timeout = -1.0
    ): string {
        list($url, $effectiveTimeout) = $this->prepareExport(
            $mediaId, $format, $lang, $maxWordsPerBlock, $includeSpeakers, $timeout
        );

        $toDirectory = is_dir($path);
        $dir = $toDirectory ? $path : dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new GastonException("Directory '" . $dir . "' does not exist or is not writable.");
        }
        $tmp = @tempnam($dir, '.gaston-export-');
        $sink = $tmp === false ? false : @fopen($tmp, 'wb');
        if ($sink === false) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            throw new GastonException("Failed to create a temporary file in '" . $dir . "'.");
        }

        try {
            if ($this->http instanceof StreamingHttpClientInterface) {
                $response = $this->http->sendToStream(
                    'GET', $url, $this->authHeaders(), $sink, $effectiveTimeout, $this->connectTimeout
                );
            } else {
                $response = $this->http->send(
                    'GET', $url, $this->authHeaders(), null, $effectiveTimeout, $this->connectTimeout
                );
                if ($response->statusCode >= 200 && $response->statusCode < 300) {
                    if (fwrite($sink, $response->body) !== strlen($response->body)) {
                        throw new GastonException("Failed to write export to '" . $tmp . "'.");
                    }
                    $response->body = '';
                }
            }
            $closed = fclose($sink);
            $sink = null;
            if (!$closed) {
                throw new GastonException("Failed to write export to '" . $tmp . "'.");
            }

            if (!$response->isOk() || $this->isJson($response)) {
                // A 2xx error payload was streamed to disk; read it back to report it.
                if ($response->body === '') {
                    $response->body = (string) file_get_contents($tmp);
                }
                $this->assertExportSucceeded($response);
            }

            $target = $path;
            if ($toDirectory) {
                $filename = self::filenameFromDisposition($response->getHeader('Content-Disposition'));
                if ($filename === null) {
                    throw new GastonException('The server did not suggest a filename; pass a file path.');
                }
                $target = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . $filename;
            }
            if (!@rename($tmp, $target)) {
                throw new GastonException("Failed to move export to '" . $target . "'.");
            }
        } catch (\Throwable $e) {
            if ($sink !== null) {
                fclose($sink);
            }
            @unlink($tmp);
            throw $e;
        }

        // tempnam() creates the file as 0600; give it the usual permissions.
        @chmod($target, 0666 & ~umask());
        return $target;
    }

    // -- sources ---------------------------------------------------------

    /**
     * List the sources of your library and the ones you monitor, paginated.
     *
     * A source is a YouTube channel, a website or your own uploads.
     *
     * @param int $page 1-based page number.
     * @return SourceList
     */
    public function listSources(int $page = 1): SourceList
    {
        return SourceList::fromArray($this->request('GET', '/source/list', array('page' => $page)));
    }

    /**
     * Add a new source by the URL of one of its videos or audio files.
     *
     * The file itself is added to your library and transcribed, which costs one
     * file from your limit.
     *
     * @param string      $url   URL of any media item of the source (not of the channel itself).
     * @param string|null $lang  Source language hint (see {@see Languages::SUPPORTED}).
     * @param int|null    $dirId Directory to place the media into.
     * @return SourceResult
     *
     * @throws BadRequestException      if $lang is not a supported language, the URL is that of a
     *                                  channel or is unsupported/private, or the file is already
     *                                  in your library.
     * @throws ConflictException        if your library already has media of this source; the
     *                                  existing source is under "source" in getPayload().
     * @throws NotFoundException        if $dirId does not refer to an existing directory.
     * @throws RateLimitException       if the file limit is reached.
     * @throws ExternalServiceException if looking up the URL or queueing the file fails upstream.
     */
    public function addSource(string $url, $lang = null, $dirId = null): SourceResult
    {
        $this->assertSupportedLanguage($lang);
        $data = $this->request(
            'POST',
            '/source',
            array('url' => $url, 'lang' => $lang, 'dir_id' => $dirId)
        );
        return SourceResult::fromArray($data);
    }

    /**
     * Turn monitoring of a source on or off.
     *
     * New media of a monitored source is added to your library automatically.
     *
     * @param string    $sourceId The source id (see {@see listSources()}).
     * @param bool|null $enabled  The desired status. If omitted, the current one is flipped.
     * @return bool Whether the source is monitored now (so false after turning monitoring off).
     *
     * @throws NotFoundException       if the source is not among your sources.
     * @throws BadRequestException     if the source cannot be monitored (see
     *                                 {@see \StreamsSro\Gaston\Model\Source::$canMonitor}).
     * @throws AuthenticationException if you are on the free plan and already monitor another
     *                                 source.
     */
    public function toggleSourceMonitoring(string $sourceId, $enabled = null): bool
    {
        $data = $this->request(
            'PATCH',
            '/source/monitoring',
            array('source_id' => $sourceId, 'enabled' => $enabled)
        );
        return !empty($data['monitoring']);
    }

    /**
     * Start downloading everything a source has ever published into your library.
     *
     * Requires a paid PRO plan (not a trial) and a YouTube channel. Runs in the
     * background and can take a long time; use {@see getSourceDownload()} for the
     * progress. A source can be downloaded only once: calling this again returns
     * the existing download.
     *
     * @param string   $sourceId The source id (see {@see listSources()}).
     * @param int|null $dirId    Directory to place the media into.
     * @return SourceDownload
     *
     * @throws AuthenticationException if your plan does not include full downloads.
     * @throws NotFoundException       if the source or the directory does not exist.
     * @throws BadRequestException     if the source is not a YouTube channel.
     * @throws RateLimitException      if this month's quota of full downloads is used up and
     *                                 there are no purchased downloads left.
     */
    public function startSourceDownload(string $sourceId, $dirId = null): SourceDownload
    {
        return SourceDownload::fromArray(
            $this->request('POST', '/source/download', array('source_id' => $sourceId, 'dir_id' => $dirId))
        );
    }

    /**
     * Fetch the progress of a full source download.
     *
     * @param string $sourceId The source id (a download has no id of its own).
     * @return SourceDownload
     *
     * @throws NotFoundException if no full download of the source was started.
     */
    public function getSourceDownload(string $sourceId): SourceDownload
    {
        return SourceDownload::fromArray(
            $this->request('GET', '/source/download', array('source_id' => $sourceId))
        );
    }

    // -- digest ----------------------------------------------------------

    /**
     * Add the media behind $url (like {@see transcribeUrl()}) and request an AI
     * digest of it: a summary and, optionally, the answer to a question.
     *
     * The digest is generated once the media is transcribed; poll
     * {@see getDigest()} or use {@see waitForDigest()}. Requesting the same
     * digest of the same media again returns the existing one.
     *
     * @param string      $url        The media URL (YouTube or web).
     * @param string|null $lang       Source language hint (see {@see Languages::SUPPORTED}).
     * @param int|null    $dirId      Directory to place the media into.
     * @param string      $detail     One of {@see Languages::DIGEST_DETAILS}: "brief" or "detailed".
     * @param string|null $question   A question to answer from the transcript (at most 2000
     *                                characters).
     * @param string|null $answerLang Language of the summary and answer. Validated by the
     *                                server, whose list differs from Languages::SUPPORTED.
     * @return Digest Only the ids and states are set; the rest comes from getDigest().
     *
     * @throws BadRequestException      if $lang or $detail is not supported, or the server
     *                                  rejects $answerLang, $question or the URL.
     * @throws AuthenticationException  if AI features are disabled for the account.
     * @throws ExternalServiceException if fetching the URL fails upstream.
     */
    public function createDigest(
        string $url,
        $lang = null,
        $dirId = null,
        string $detail = Languages::DIGEST_DETAIL_BRIEF,
        $question = null,
        $answerLang = null
    ): Digest {
        $this->assertSupportedLanguage($lang);
        if (!in_array($detail, Languages::DIGEST_DETAILS, true)) {
            throw new BadRequestException(
                "Digest detail '" . $detail . "' is not supported.",
                null,
                Languages::DIGEST_DETAILS
            );
        }
        $data = $this->request('POST', '/digest', array(
            'url' => $url,
            'lang' => $lang,
            'dir_id' => $dirId,
            // Leave the server default implicit.
            'detail' => $detail === Languages::DIGEST_DETAIL_BRIEF ? null : $detail,
            'question' => $question,
            'answer_lang' => $answerLang,
        ));
        return Digest::fromArray($data);
    }

    /**
     * Fetch a digest and its current state.
     *
     * A digest that failed is returned (with {@see Digest::isFailed()} true and
     * {@see Digest::$error} set) rather than thrown, so polling code can tell a
     * failed digest from a failed request.
     *
     * @param string $digestId The digest id returned by {@see createDigest()}.
     * @return Digest
     *
     * @throws AuthenticationException if AI features are disabled for the account.
     * @throws NotFoundException       if the digest does not exist.
     */
    public function getDigest(string $digestId): Digest
    {
        return Digest::fromArray(
            $this->request('GET', '/digest', array('digest_id' => $digestId), null, null, true)
        );
    }

    /**
     * Poll a digest until it is ready or has failed.
     *
     * Transcribing a long recording takes minutes, hence the generous default
     * timeout.
     *
     * @param string $digestId
     * @param float  $timeout  Give up after this many seconds (0 = wait indefinitely).
     * @param float  $interval Seconds to wait between polls.
     * @return Digest A finished digest; check {@see Digest::isFailed()}.
     *
     * @throws GastonException if the digest is not finished within $timeout.
     */
    public function waitForDigest(string $digestId, float $timeout = 900.0, float $interval = 10.0): Digest
    {
        $deadline = $timeout > 0 ? microtime(true) + $timeout : null;
        while (true) {
            $digest = $this->getDigest($digestId);
            if ($digest->isFinished()) {
                return $digest;
            }
            $wait = max(0.0, $interval);
            if ($deadline !== null) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    throw new GastonException(
                        "Digest '" . $digestId . "' was not finished within " . $timeout
                        . ' seconds (last state: ' . ($digest->digestState ?: 'unknown') . ').'
                    );
                }
                $wait = min($wait, $remaining);
            }
            if ($wait > 0) {
                usleep((int) round($wait * 1000000));
            }
        }
    }

    // -- directories -----------------------------------------------------

    /**
     * Return the full nested directory tree for the user.
     *
     * @return array
     */
    public function directoryTree(): array
    {
        return $this->request('GET', '/directory/tree');
    }

    /**
     * Create a directory, optionally nested under $dirId.
     *
     * @param string   $title
     * @param int|null $dirId
     * @return Directory
     */
    public function createDirectory(string $title, $dirId = null): Directory
    {
        return Directory::fromArray(
            $this->request('POST', '/directory', array('title' => $title, 'dir_id' => $dirId))
        );
    }

    /**
     * Delete a directory. Returns true on success.
     *
     * @param int $dirId
     * @return bool
     */
    public function deleteDirectory(int $dirId): bool
    {
        $data = $this->request('DELETE', '/directory', array('dir_id' => $dirId));
        if (is_array($data)) {
            return !empty($data['result']);
        }
        return (bool) $data;
    }

    /**
     * Rename a directory and/or move it under $parentId.
     *
     * @param int      $dirId
     * @param string   $title
     * @param int|null $parentId
     * @return Directory
     */
    public function updateDirectory(int $dirId, string $title, $parentId = null): Directory
    {
        return Directory::fromArray(
            $this->request(
                'PATCH',
                '/directory',
                array('dir_id' => $dirId, 'title' => $title, 'parent_id' => $parentId)
            )
        );
    }

    // -- search ----------------------------------------------------------

    /**
     * Search for sentences across all transcribed media.
     *
     * The query supports a subset of the Lucene query_string syntax: boolean
     * AND/OR/NOT, grouping with parentheses, quoted phrases for exact matches
     * and trailing wildcards. Leading wildcards, field selectors, fuzzy (~),
     * boosts (^) and ranges are stripped server-side.
     *
     * @param string        $query  Full text query (must be at least 3 characters).
     * @param int           $from   Offset of the first result (for pagination).
     * @param int           $max    Maximum number of results to return.
     * @param int[]|string[]|null $dirIds Restrict the search to one or more directory ids.
     * @param string|null   $lang   Restrict the search to a single language.
     * @param int|string|null $mediaId Restrict the search to a single media.
     * @return SearchResults
     *
     * @throws BadRequestException if the query is shorter than 3 characters.
     */
    public function search(string $query, int $from = 0, int $max = 50, $dirIds = null, $lang = null, $mediaId = null): SearchResults
    {
        if (strlen($query) < 3) {
            throw new BadRequestException('Query must be at least 3 characters.');
        }
        $params = array(
            'query' => $query,
            '_from' => $from,
            '_max' => $max,
            'lang' => $lang,
        );
        if ($dirIds !== null) {
            $ids = array();
            foreach ($dirIds as $id) {
                $ids[] = (string) $id;
            }
            $params['dir_ids'] = $ids;
        }
        if ($mediaId !== null) {
            $params['media_id'] = (string) $mediaId;
        }
        return SearchResults::fromArray($this->request('GET', '/sentence/search', $params));
    }

    // -- low level -------------------------------------------------------

    /**
     * @param string|resource $file
     * @return UploadFile
     *
     * @throws GastonException
     */
    private function buildUpload($file): UploadFile
    {
        if (is_string($file)) {
            if (!is_readable($file)) {
                throw new GastonException("File '" . $file . "' does not exist or is not readable.");
            }
            return UploadFile::fromPath($file);
        }
        if (is_resource($file)) {
            $contents = stream_get_contents($file);
            if ($contents === false) {
                throw new GastonException('Failed to read the provided file stream.');
            }
            return UploadFile::fromContents($contents);
        }
        throw new GastonException('transcribe() expects a file path or a stream resource.');
    }

    /**
     * @param string|null $lang
     *
     * @throws BadRequestException
     */
    private function assertSupportedLanguage($lang)
    {
        if ($lang !== null && !Languages::isSupported($lang)) {
            throw new BadRequestException(
                "Language '" . $lang . "' is not supported.",
                null,
                Languages::SUPPORTED
            );
        }
    }

    /**
     * @param string          $method
     * @param string          $path
     * @param array           $params
     * @param UploadFile|null $upload
     * @param float|null      $timeout Per-call read timeout; null uses the default timeout.
     * @param bool            $digest  Whether a digest payload is expected (see handleResponse()).
     * @return mixed Decoded JSON (array) or, for non-JSON success responses, the raw body string.
     *
     * @throws GastonException
     */
    private function request($method, $path, array $params = array(), $upload = null, $timeout = null, $digest = false)
    {
        $headers = $this->authHeaders();
        $headers['Accept'] = 'application/json';

        $effectiveTimeout = $timeout === null ? $this->timeout : $timeout;
        $response = $this->http->send(
            $method, $this->buildUrl($path, $params), $headers, $upload, $effectiveTimeout, $this->connectTimeout
        );

        return $this->handleResponse($response, $digest);
    }

    /**
     * @param string $path
     * @param array  $params
     * @return string
     */
    private function buildUrl($path, array $params): string
    {
        $url = $this->baseUrl . $path;
        $query = $this->buildQuery($params);
        if ($query !== '') {
            $url .= '?' . $query;
        }
        return $url;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return array('token' => $this->token);
    }

    /**
     * Validate export arguments and return the request URL and timeout.
     *
     * @return array{0: string, 1: float}
     *
     * @throws BadRequestException
     */
    private function prepareExport($mediaId, $format, $lang, $maxWordsPerBlock, $includeSpeakers, $timeout): array
    {
        if (!in_array($format, Languages::EXPORT_FORMATS, true)) {
            throw new BadRequestException(
                "Export format '" . $format . "' is not supported.",
                null,
                Languages::EXPORT_FORMATS
            );
        }
        if ($maxWordsPerBlock < 0) {
            throw new BadRequestException('maxWordsPerBlock cannot be negative.');
        }
        if ($timeout < 0) {
            $timeout = $format === 'audio' ? $this->uploadTimeout : $this->timeout;
        }

        $url = $this->buildUrl('/media/export', array(
            'media_id' => $mediaId,
            'format' => $format,
            'lang' => $lang,
            // Leave server defaults implicit.
            'max_words_per_block' => $maxWordsPerBlock ?: null,
            'include_speakers' => $includeSpeakers ?: null,
        ));
        return array($url, $timeout);
    }

    /**
     * Throw for a failed export response.
     *
     * Successful exports are never JSON (a transcript might still happen to
     * parse as JSON, so the body is not sniffed); errors always are.
     *
     * @param Response $response
     *
     * @throws GastonException
     */
    private function assertExportSucceeded(Response $response)
    {
        if ($response->isOk() && !$this->isJson($response)) {
            return;
        }
        $this->handleResponse($response);
        throw new GastonApiException(
            'Unexpected JSON response to an export request.',
            $response->statusCode
        );
    }

    /**
     * @param Response $response
     * @return bool
     */
    private function isJson(Response $response): bool
    {
        $contentType = $response->getHeader('Content-Type');
        return $contentType !== null && stripos(ltrim($contentType), 'application/json') === 0;
    }

    /**
     * Extract the filename from a Content-Disposition header.
     *
     * Prefers the RFC 5987 "filename*" (UTF-8) form over the ASCII fallback.
     *
     * @param string|null $header
     * @return string|null
     */
    private static function filenameFromDisposition($header)
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (preg_match("/filename\\*\\s*=\\s*[^']*'[^']*'([^;]+)/i", $header, $m)) {
            $name = rawurldecode(trim($m[1]));
        } elseif (preg_match('/filename\s*=\s*"([^"]*)"|filename\s*=\s*([^;]+)/i', $header, $m)) {
            $name = trim(isset($m[2]) ? $m[2] : $m[1]);
        } else {
            return null;
        }
        // Never let a server-supplied name escape the target directory.
        $name = str_replace('\\', '/', $name);
        $slash = strrpos($name, '/');
        if ($slash !== false) {
            $name = substr($name, $slash + 1);
        }
        return ($name === '' || $name === '.' || $name === '..') ? null : $name;
    }

    /**
     * @param Response $response
     * @param bool     $digest Whether a digest payload is expected. A failed digest is a 2xx
     *                         response carrying both "digest_id" and "error"; that is the
     *                         digest's own state, not a failed request.
     * @return mixed
     *
     * @throws GastonException
     */
    private function handleResponse(Response $response, $digest = false)
    {
        $body = json_decode($response->body, true);
        $decoded = json_last_error() === JSON_ERROR_NONE;

        if (!$decoded) {
            if ($response->isOk()) {
                return $response->body;
            }
            throw new GastonApiException(
                'Non-JSON response from server: ' . substr($response->body, 0, 200),
                $response->statusCode
            );
        }

        // The API signals failures both via HTTP status codes and via an
        // "error" key in an otherwise 200 response. Handle both.
        $errorMessage = (is_array($body) && isset($body['error'])) ? $body['error'] : null;
        if ($digest && $response->isOk() && isset($body['digest_id'])) {
            $errorMessage = null;
        }

        if (!$response->isOk() || $errorMessage !== null) {
            $exceptionClass = isset(self::$statusExceptions[$response->statusCode])
                ? self::$statusExceptions[$response->statusCode]
                : GastonApiException::class;

            $details = null;
            if (is_array($body)) {
                if (isset($body['details'])) {
                    $details = $body['details'];
                } elseif (isset($body['supported_languages'])) {
                    $details = $body['supported_languages'];
                } elseif (isset($body['supportedLanguages'])) {
                    $details = $body['supportedLanguages'];
                }
            }

            $message = $errorMessage !== null
                ? $errorMessage
                : 'Request failed with status ' . $response->statusCode;

            throw new $exceptionClass($message, $response->statusCode, $details, $body);
        }

        return $body;
    }

    /**
     * Build a query string, dropping null values and repeating list parameters
     * (so dir_ids => [1, 2] becomes "dir_ids=1&dir_ids=2", matching the API).
     *
     * @param array $params
     * @return string
     */
    private function buildQuery(array $params): string
    {
        $pairs = array();
        foreach ($params as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    $pairs[] = rawurlencode($key) . '=' . rawurlencode($this->scalarToString($item));
                }
                continue;
            }
            $pairs[] = rawurlencode($key) . '=' . rawurlencode($this->scalarToString($value));
        }
        return implode('&', $pairs);
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function scalarToString($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return (string) $value;
    }
}