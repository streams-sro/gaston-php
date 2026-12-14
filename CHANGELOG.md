# Changelog

All notable changes to this project are documented here. This project follows
[Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-14

### Added
- `listSources()` to list the sources (YouTube channels, websites, uploads) of
  the library and the monitored ones, and `addSource()` to add a new source by
  the URL of one of its media. Adding a source that is already in the library
  throws `ConflictException`.
- `toggleSourceMonitoring()` to turn automatic adding of a source's new media on
  or off. Returns whether the source is monitored now.
- `startSourceDownload()` and `getSourceDownload()` to download everything a
  source has ever published (paid PRO plan only) and follow the progress.
- `Source`, `SourceList`, `SourceResult` and `SourceDownload` models, plus
  `Languages::SOURCE_TYPE_*` and `Languages::SOURCE_DOWNLOAD_STATE_*`.
- `Media::$truncated` and `Media::$truncatedReason`, set by `getMedia()` when the
  free plan limits the transcript to its first 30 minutes.

### Changed
- Documented that the paid plan requirement for exporting audio and media longer
  than 30 minutes applies only to files added in the Gaston web app, not to files
  added through the API.

### Fixed
- Irish (`ga`) was missing from `Languages::SUPPORTED`, so the client rejected it
  as a source language although the API accepts it.

## [0.9.0] - 2026-11-28

### Added
- `deleteMedia()` to delete a media item from the library. Returns `true` on
  success; media that is still being processed throws the new
  `ConflictException` (HTTP 409), media not in the library throws
  `NotFoundException`.

## [0.8.0] - 2026-11-15

### Added
- `createDigest()` to add the media behind a URL and request an AI digest of
  it (a `brief` or `detailed` summary, optionally with the answer to a
  question), `getDigest()` to fetch it, and `waitForDigest()` to poll until it
  is ready or has failed (default timeout 900s, polling every 10s).
- `Digest`, `DigestText` and `DigestCitation` models. A failed digest is
  returned with `Digest::isFailed()` true rather than thrown, even though the
  API reports it with an `error` key.
- `Languages::DIGEST_STATE_*`, `Languages::DIGEST_DETAIL_*` and
  `Languages::DIGEST_DETAILS`. The digest answer language is validated by the
  server, not against `Languages::SUPPORTED`.

## [0.7.0] - 2026-10-04

### Added
- `exportMedia()` to export a media item as `text`, `text_timestamps`, `csv`,
  `srt` or `audio`, returning a `MediaExport` (content, server-suggested
  filename and content type, plus `save()`). `srt` exports support
  `$maxWordsPerBlock` and `$includeSpeakers`.
- `exportMediaToFile()` to stream an export straight to disk (recommended
  for audio). It writes to a temporary file first, so a failed export leaves
  nothing behind.
- `Languages::EXPORT_FORMATS` listing the supported export formats.
- `Response::$headers` / `Response::getHeader()`; `CurlHttpClient` now
  captures response headers.
- `StreamingHttpClientInterface`, an optional transport extension for
  streaming a response body into a stream. `CurlHttpClient` implements it;
  custom transports that only implement `HttpClientInterface` still work
  (exports are then buffered in memory before being written).

## [0.6.0] - 2026-07-07

### Added
- `alignTranslation()` for word-level alignment of a translation against
  source timestamps, returning `AlignTranslationResult`. Progress is
  surfaced via the new `Media::$translationAlignment` field.
- `Media::$directoryId`, populated when the API includes `directory_id`
  (currently only on `listMedia()`/`directoryTree()` results, not
  `getMedia()`).

### Changed
- `moveMedia()` now returns a `Media` object, matching `getMedia()`'s shape.

## [0.5.0] - 2026-07-04

### Added
- `search()` accepts an optional `$mediaId` parameter to restrict full-text
  search to a single media.
- `ExternalServiceException`, thrown on HTTP 502 when an upstream dependency
  (e.g. fetching/downloading a video URL) fails.

## [0.4.0] - 2026-06-28

First release of the PHP client, ported from the Python client. The version is
aligned with the Python `gaston` package.

### Added
- `GastonClient` covering the full Gaston API: user, media (transcribe, upload,
  transcribe-url, translate, diarize), directories and sentence search.
- Typed response models (`User`, `Usage`, `Media`, `MediaList`, `Sentence`,
  `Directory`, `TranscribeResult`, `TranslateResult`, `SearchResults`).
- Exception hierarchy (`GastonException`, `GastonApiException`,
  `AuthenticationException`, `BadRequestException`, `NotFoundException`,
  `RateLimitException`) thrown from API errors.
- Separate, generous upload timeout for the file-upload endpoint.
- Pluggable HTTP transport (`HttpClientInterface`) with a dependency-free
  cURL implementation (`CurlHttpClient`).
- `Sentence::getText()` resolves the sentence text from the `text`, `sentence`
  or `body` field (GET /media returns it under `body`).
- `MediaList` yields hydrated `Media` objects, so list items have the same
  shape as `getMedia()`.
- Runs on PHP 7.0+ with only the `curl` and `json` extensions; no third-party
  runtime dependencies.

[0.7.0]: https://github.com/streams-sro/gaston-php/releases/tag/v0.7.0
[0.6.0]: https://github.com/streams-sro/gaston-php/releases/tag/v0.6.0
[0.5.0]: https://github.com/streams-sro/gaston-php/releases/tag/v0.5.0
[0.4.0]: https://github.com/streams-sro/gaston-php/releases/tag/v0.4.0