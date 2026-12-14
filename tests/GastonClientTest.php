<?php

namespace StreamsSro\Gaston\Tests;

use PHPUnit\Framework\TestCase;
use StreamsSro\Gaston\Exception\AuthenticationException;
use StreamsSro\Gaston\Exception\BadRequestException;
use StreamsSro\Gaston\Exception\ConflictException;
use StreamsSro\Gaston\Exception\ExternalServiceException;
use StreamsSro\Gaston\Exception\GastonApiException;
use StreamsSro\Gaston\Exception\GastonException;
use StreamsSro\Gaston\Exception\NotFoundException;
use StreamsSro\Gaston\Exception\RateLimitException;
use StreamsSro\Gaston\GastonClient;
use StreamsSro\Gaston\Languages;
use StreamsSro\Gaston\Model\MediaExport;
use StreamsSro\Gaston\Model\Source;

/**
 * Tests for GastonClient using a fake HTTP transport.
 *
 * Mirrors the Python client's test suite.
 */
class GastonClientTest extends TestCase
{
    /** @var FakeHttpClient */
    private $http;

    /** @var GastonClient */
    private $client;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->client = new GastonClient('gapi-test', 30.0, 600.0, 10.0, $this->http);
    }

    public function testMe()
    {
        $this->http->queueJson(array(
            'id' => 'u1',
            'email' => 'a@b.c',
            'enabled' => true,
            'usage' => array('filesLeft' => 7),
        ));

        $me = $this->client->me();

        $this->assertSame('u1', $me->id);
        $this->assertSame('a@b.c', $me->email);
        $this->assertTrue($me->enabled);
        $this->assertSame(7, $me->usage->filesLeft);

        $call = $this->http->lastCall();
        $this->assertSame('gapi-test', $call['headers']['token']);
        $this->assertStringEndsWith('/user/me', $call['url']);
    }

    public function testListMediaSkipsNullParams()
    {
        $this->http->queueJson(array(
            'media' => array(array('id' => 'm1')),
            'total' => 1,
            'pages' => 1,
        ));

        $result = $this->client->listMedia(2);

        $this->assertCount(1, $result);
        $this->assertSame(1, $result->total);
        $items = iterator_to_array($result);
        // List items are hydrated Media objects, like getMedia().
        $this->assertInstanceOf(\StreamsSro\Gaston\Model\Media::class, $items[0]);
        $this->assertSame('m1', $items[0]->id);

        $url = $this->http->lastCall()['url'];
        $this->assertStringNotContainsString('dir_id', $url);
        $this->assertStringContainsString('page=2', $url);
    }

    public function testGetMediaParsesSentences()
    {
        $this->http->queueJson(array(
            'id' => 'm1',
            'title' => 'T',
            'state' => 'transcribed',
            'available_languages' => array('en' => 100),
            'sentences' => array(array('id' => 1, 'text' => 'hi', 'speaker' => 'A')),
            'diarized_sentences' => array(),
        ));

        $media = $this->client->getMedia('m1', 'en');

        $this->assertSame('T', $media->title);
        $this->assertSame('hi', $media->sentences[0]->getText());
        $this->assertSame('A', $media->sentences[0]->speaker);
        $this->assertSame(array('en' => 100), $media->availableLanguages);
    }

    public function testGetMediaSentenceTextFromBodyField()
    {
        // The live GET /media endpoint returns sentence text under "body".
        $this->http->queueJson(array(
            'id' => 'm1',
            'sentences' => array(array('id' => 1, 'body' => 'hello there', 'speaker' => 2)),
        ));

        $media = $this->client->getMedia('m1');

        $this->assertSame('hello there', $media->sentences[0]->getText());
    }

    public function testGetMediaTruncated()
    {
        $this->http->queueJson(array(
            'id' => 'm1', 'sentences' => array(), 'truncated' => true, 'truncated_reason' => 'Free plan.',
        ));
        $this->http->queueJson(array('id' => 'm1', 'sentences' => array(), 'truncated' => false));
        $this->http->queueJson(array('id' => 'm1'));

        $media = $this->client->getMedia('m1');
        $this->assertTrue($media->truncated);
        $this->assertSame('Free plan.', $media->truncatedReason);

        $media = $this->client->getMedia('m1');
        $this->assertFalse($media->truncated);
        $this->assertNull($media->truncatedReason);

        // PATCH /media does not send the field at all.
        $media = $this->client->moveMedia('m1');
        $this->assertFalse($media->truncated);
        $this->assertNull($media->truncatedReason);
    }

    public function testMoveMediaReturnsMedia()
    {
        $this->http->queueJson(array(
            'id' => 'm1',
            'title' => 'T',
            'state' => 'transcribed',
            'file' => 'https://cdn.example.com/m1.mp4',
            'available_languages' => array('en' => 100),
            'sentences' => array(),
            'diarized_sentences' => array(),
            'directory_id' => 5,
        ));

        $media = $this->client->moveMedia('m1', 5);

        $this->assertSame('m1', $media->id);
        $this->assertSame('https://cdn.example.com/m1.mp4', $media->file);
        $this->assertSame(5, $media->directoryId);
        $this->assertStringContainsString('dir_id=5', $this->http->lastCall()['url']);
    }

    public function testTranscribeFromStream()
    {
        $this->http->queueJson(array('id' => 'me123', 'state' => 'uploaded'));

        $fh = fopen('php://memory', 'r+');
        fwrite($fh, 'fake audio');
        rewind($fh);

        $result = $this->client->transcribe($fh, null, null, 'clip');

        $this->assertSame('me123', $result->id);
        $this->assertSame('uploaded', $result->state);

        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertNotNull($call['upload']);
        $this->assertStringContainsString('title=clip', $call['url']);
        // The generous upload timeout is used, not the ordinary 30s one.
        $this->assertSame(600.0, $call['timeout']);
    }

    public function testTranscribeRejectsBadLang()
    {
        $this->expectException(BadRequestException::class);
        $fh = fopen('php://memory', 'r+');
        $this->client->transcribe($fh, 'zz');
    }

    public function testTranslateRejectsBadLang()
    {
        $this->expectException(BadRequestException::class);
        $this->client->translate('m1', 'zz');
    }

    public function testTranslateLowercasesTarget()
    {
        $this->http->queueJson(array(
            'id' => 'm1',
            'available_languages' => array('en' => 100, 'de' => 0),
        ));

        $result = $this->client->translate('m1', 'DE');

        $this->assertSame(0, $result->availableLanguages['de']);
        $this->assertStringContainsString('target_lang=de', $this->http->lastCall()['url']);
    }

    public function testAlignTranslationRejectsBadLang()
    {
        $this->expectException(BadRequestException::class);
        $this->client->alignTranslation('m1', 'zz');
    }

    public function testAlignTranslation()
    {
        $this->http->queueJson(array(
            'id' => 'm1',
            'target_lang' => 'de',
            'alignment_progress' => 0,
        ));

        $result = $this->client->alignTranslation('m1', 'DE', false);

        $this->assertSame('m1', $result->id);
        $this->assertSame('de', $result->targetLang);
        $this->assertSame(0, $result->alignmentProgress);
        $url = $this->http->lastCall()['url'];
        $this->assertStringContainsString('target_lang=de', $url);
        $this->assertStringContainsString('clamp=false', $url);
    }

    public function testAlignTranslationOmitsClampWhenUnset()
    {
        $this->http->queueJson(array(
            'id' => 'm1',
            'target_lang' => 'de',
            'alignment_progress' => 0,
        ));

        $this->client->alignTranslation('m1', 'de');

        $this->assertStringNotContainsString('clamp', $this->http->lastCall()['url']);
    }

    public function testSearchBuildsParams()
    {
        $this->http->queueJson(array(
            'results' => array(
                array('_sentence' => array('body' => 'a'), '_highlight' => array('body' => array('<hlt>a</hlt>'))),
                array('_sentence' => array('body' => 'b'), '_highlight' => array('body' => array('<hlt>b</hlt>'))),
            ),
            'total' => array('value' => 2, 'relation' => 'eq'),
        ));

        $results = $this->client->search('hello world', 0, 10, array(1, 2), 'en');

        $this->assertCount(2, $results);
        $this->assertSame(2, $results->total);
        $this->assertSame('a', $results->results[0]['_sentence']['body']);

        $url = $this->http->lastCall()['url'];
        $this->assertStringContainsString('_from=0', $url);
        $this->assertStringContainsString('_max=10', $url);
        $this->assertStringContainsString('dir_ids=1', $url);
        $this->assertStringContainsString('dir_ids=2', $url);
    }

    public function testSearchByMediaId()
    {
        $this->http->queueJson(array(
            'results' => array(),
            'total' => array('value' => 0, 'relation' => 'eq'),
        ));

        $this->client->search('hello world', 0, 10, null, null, 'me...');

        $url = $this->http->lastCall()['url'];
        $this->assertStringContainsString('media_id=me...', $url);
    }

    public function testSearchTooShort()
    {
        $this->expectException(BadRequestException::class);
        $this->client->search('hi');
    }

    public function testAuthErrorFromStatus()
    {
        $this->http->queueJson(array('error' => 'Token is invalid or user is disabled'), 403);
        $this->expectException(AuthenticationException::class);
        $this->client->me();
    }

    public function testRateLimitError()
    {
        $this->http->queueJson(array('error' => 'File limit reached'), 429);
        $this->expectException(RateLimitException::class);
        $fh = fopen('php://memory', 'r+');
        $this->client->transcribe($fh);
    }

    public function testExternalServiceErrorFromStatus()
    {
        $this->http->queueJson(array('error' => 'Failed to fetch URL info'), 502);
        $this->expectException(ExternalServiceException::class);
        $this->client->transcribeUrl('http://x');
    }

    public function testErrorKeyOn200Response()
    {
        // The API sometimes returns an error body with a 200 status.
        $this->http->queueJson(array('error' => "This URL isn't supported or may be private."), 200);
        try {
            $this->client->transcribeUrl('http://x');
            $this->fail('Expected a GastonApiException.');
        } catch (GastonApiException $e) {
            $this->assertStringContainsString('supported', $e->getMessage());
        }
    }

    public function testDeleteDirectoryReturnsBool()
    {
        $this->http->queueJson(array('result' => true));
        $this->assertTrue($this->client->deleteDirectory(5));
    }

    public function testDeleteMedia()
    {
        $this->http->queueJson(array('id' => 'me1', 'result' => true, 'deleted' => true));
        $this->assertTrue($this->client->deleteMedia('me1'));
        $this->assertSame('DELETE', $this->http->calls[0]['method']);
        $this->assertStringContainsString('media_id=me1', $this->http->calls[0]['url']);
    }

    public function testDeleteMediaProcessingThrowsConflict()
    {
        $this->http->queueJson(
            array('error' => "Media 'me1' is being processed and cannot be deleted yet.", 'state' => 'transcribing'),
            409
        );
        try {
            $this->client->deleteMedia('me1');
            $this->fail('Expected a ConflictException.');
        } catch (ConflictException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $payload = $e->getPayload();
            $this->assertSame('transcribing', $payload['state']);
        }
    }

    public function testDeleteMediaNotFound()
    {
        $this->http->queueJson(array('error' => "Media 'x' not found."), 404);
        $this->expectException(NotFoundException::class);
        $this->client->deleteMedia('x');
    }

    public function testRequiresToken()
    {
        $previous = getenv('GASTON_API_TOKEN');
        putenv('GASTON_API_TOKEN');
        try {
            $this->expectException(GastonException::class);
            new GastonClient();
        } finally {
            if ($previous !== false) {
                putenv('GASTON_API_TOKEN=' . $previous);
            }
        }
    }

    public function testDefaultBaseUrl()
    {
        $previousOverride = getenv(GastonClient::BASE_URL_OVERRIDE_ENV);
        putenv(GastonClient::BASE_URL_OVERRIDE_ENV);
        try {
            $http = new FakeHttpClient();
            $http->queueJson(array('id' => 'u1'));
            $client = new GastonClient('gapi-test', 30.0, 600.0, 10.0, $http);
            $client->me();
            $this->assertStringStartsWith('https://api.gaston.live/', $http->lastCall()['url']);
        } finally {
            if ($previousOverride !== false) {
                putenv(GastonClient::BASE_URL_OVERRIDE_ENV . '=' . $previousOverride);
            }
        }
    }

    public function testExportMediaText()
    {
        $this->http->queueRaw("Hello world.\n", 200, array(
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"zaznam\"; filename*=UTF-8''Z%C3%A1znam.txt",
        ));

        $export = $this->client->exportMedia('m1', 'text', 'sk');

        $this->assertSame("Hello world.\n", $export->content);
        $this->assertSame('Záznam.txt', $export->filename);
        $this->assertStringStartsWith('text/plain', $export->contentType);
        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertStringContainsString('/media/export?', $call['url']);
        $this->assertStringContainsString('media_id=m1', $call['url']);
        $this->assertStringContainsString('format=text', $call['url']);
        $this->assertStringContainsString('lang=sk', $call['url']);
        // srt-only defaults must not be sent
        $this->assertStringNotContainsString('max_words_per_block', $call['url']);
        $this->assertStringNotContainsString('include_speakers', $call['url']);
        $this->assertSame(30.0, $call['timeout']);
    }

    public function testExportMediaJsonLikeTranscriptIsNotParsed()
    {
        // A transcript that happens to be valid JSON must still come back as text.
        $this->http->queueRaw('123', 200, array('Content-Type' => 'text/plain; charset=utf-8'));
        $this->assertSame('123', $this->client->exportMedia('m1', 'text')->content);
    }

    public function testExportMediaSrtOptions()
    {
        $this->http->queueRaw("1\n", 200, array('Content-Type' => 'application/x-subrip; charset=utf-8'));
        $this->client->exportMedia('m1', 'srt', null, 8, true);
        $url = $this->http->lastCall()['url'];
        $this->assertStringContainsString('max_words_per_block=8', $url);
        $this->assertStringContainsString('include_speakers=true', $url);
    }

    public function testExportMediaAudioUsesUploadTimeout()
    {
        $this->http->queueRaw("\x00audio", 200, array('Content-Type' => 'audio/mpeg'));
        $this->client->exportMedia('m1', 'audio');
        $this->assertSame(600.0, $this->http->lastCall()['timeout']);
    }

    public function testExportMediaError()
    {
        $this->http->queueJson(array('error' => "Media 'm1' not found."), 404);
        $this->expectException(NotFoundException::class);
        $this->client->exportMedia('m1', 'csv');
    }

    public function testExportMediaPaidPlanError()
    {
        $this->http->queueJson(array('error' => 'Exporting audio requires a paid plan.'), 403);
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('paid plan');
        $this->client->exportMedia('m1', 'audio');
    }

    public function testExportMediaUnexpectedJsonOn200()
    {
        $this->http->queueJson(array('result' => 'ok'));
        $this->expectException(GastonApiException::class);
        $this->client->exportMedia('m1', 'text');
    }

    public function testExportMediaRejectsBadFormat()
    {
        $this->expectException(BadRequestException::class);
        $this->client->exportMedia('m1', 'pdf');
    }

    public function testExportMediaRejectsNegativeBlockSize()
    {
        $this->expectException(BadRequestException::class);
        $this->client->exportMedia('m1', 'srt', null, -1);
    }

    public function testMediaExportSave()
    {
        $dir = $this->makeTempDir();
        $export = new MediaExport('a,b', 'out.csv', 'text/csv');
        $path = $export->save($dir);
        $this->assertSame($dir . DIRECTORY_SEPARATOR . 'out.csv', $path);
        $this->assertSame('a,b', file_get_contents($path));
    }

    public function testExportMediaToFileUsesServerFilename()
    {
        $dir = $this->makeTempDir();
        $http = new FakeStreamingHttpClient();
        $http->queueRaw("\x00audio-bytes", 200, array(
            'Content-Type' => 'audio/mpeg',
            'Content-Disposition' => 'attachment; filename="../../evil.mp3"',
        ));
        $client = new GastonClient('gapi-test', 30.0, 600.0, 10.0, $http);

        $path = $client->exportMediaToFile('m1', $dir, 'audio');

        $this->assertSame(1, $http->streamCalls);
        $this->assertSame($dir . DIRECTORY_SEPARATOR . 'evil.mp3', $path);
        $this->assertSame("\x00audio-bytes", file_get_contents($path));
        $this->assertSame(array('evil.mp3'), $this->listDir($dir));
    }

    public function testExportMediaToFileExplicitPath()
    {
        $dir = $this->makeTempDir();
        $this->http->queueRaw("a,b\n", 200, array('Content-Type' => 'text/csv; charset=utf-8'));
        $target = $dir . '/out.csv';

        $this->assertSame($target, $this->client->exportMediaToFile('m1', $target, 'csv'));
        $this->assertSame("a,b\n", file_get_contents($target));
        $this->assertSame(array('out.csv'), $this->listDir($dir));
    }

    public function testExportMediaToFileErrorWritesNothing()
    {
        $dir = $this->makeTempDir();
        $http = new FakeStreamingHttpClient();
        $http->queueJson(array('error' => 'No transcription found.'), 404);
        $client = new GastonClient('gapi-test', 30.0, 600.0, 10.0, $http);

        try {
            $client->exportMediaToFile('m1', $dir . '/out.txt', 'text');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException $e) {
            $this->assertSame(array(), $this->listDir($dir));
        }
    }

    public function testExportMediaToFileStreamedJsonErrorWritesNothing()
    {
        $dir = $this->makeTempDir();
        $http = new FakeStreamingHttpClient();
        $http->queueJson(array('error' => 'Something went wrong.'));
        $client = new GastonClient('gapi-test', 30.0, 600.0, 10.0, $http);

        try {
            $client->exportMediaToFile('m1', $dir . '/out.txt', 'text');
            $this->fail('Expected GastonApiException');
        } catch (GastonApiException $e) {
            $this->assertStringContainsString('Something went wrong.', $e->getMessage());
            $this->assertSame(array(), $this->listDir($dir));
        }
    }

    public function testExportMediaToFileWithoutSuggestedFilename()
    {
        $dir = $this->makeTempDir();
        $this->http->queueRaw('text', 200, array('Content-Type' => 'text/plain'));

        try {
            $this->client->exportMediaToFile('m1', $dir, 'text');
            $this->fail('Expected GastonException');
        } catch (GastonException $e) {
            $this->assertSame(array(), $this->listDir($dir));
        }
    }

    public function testListSources()
    {
        $this->http->queueJson(array('sources' => array($this->sourceData()), 'total' => 51, 'pages' => 2));

        $page = $this->client->listSources(2);

        $this->assertCount(1, $page);
        $this->assertSame(51, $page->total);
        $this->assertSame(2, $page->pages);
        $items = iterator_to_array($page);
        $source = $items[0];
        $this->assertInstanceOf(Source::class, $source);
        $this->assertSame('so1', $source->id);
        $this->assertSame('Bees', $source->title);
        $this->assertSame(Languages::SOURCE_TYPE_YOUTUBE, $source->type);
        $this->assertSame('https://cdn/x.jpg', $source->thumbnail);
        $this->assertNull($source->language);
        $this->assertTrue($source->canMonitor);
        $this->assertFalse($source->monitoring);
        $this->assertSame(3, $source->mediaCount);
        $this->assertSame('2026-12-01T10:00:00', $source->lastPublishedAt);
        $this->assertSame($this->sourceData(), $source->raw);

        $this->assertLastRequest('GET', '/source/list', array('page' => '2'));
    }

    public function testAddSource()
    {
        $this->http->queueJson(array(
            'source' => $this->sourceData(),
            'media' => array('id' => 'me1', 'state' => 'pending'),
        ));

        $added = $this->client->addSource('https://youtu.be/x', 'en', 5);

        $this->assertSame('so1', $added->source->id);
        $this->assertSame('me1', $added->media->id);
        $this->assertSame('pending', $added->media->state);
        $this->assertLastRequest('POST', '/source', array(
            'url' => 'https://youtu.be/x', 'lang' => 'en', 'dir_id' => '5',
        ));
    }

    public function testAddSourceRejectsBadLang()
    {
        try {
            $this->client->addSource('https://youtu.be/x', 'xx');
            $this->fail('Expected a BadRequestException.');
        } catch (BadRequestException $e) {
            $this->assertStringContainsString("'xx'", $e->getMessage());
        }
        $this->assertSame(array(), $this->http->calls);
    }

    public function testAddSourceAlreadyAdded()
    {
        $this->http->queueJson(
            array('error' => 'You already have this source.', 'source' => $this->sourceData()),
            409
        );
        try {
            $this->client->addSource('https://youtu.be/x');
            $this->fail('Expected a ConflictException.');
        } catch (ConflictException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('so1', $e->getPayload()['source']['id']);
        }
    }

    public function testIrishIsAcceptedAsSourceLanguage()
    {
        $this->http->queueJson(array('source' => $this->sourceData(), 'media' => array('id' => 'me1')));
        $this->client->addSource('https://youtu.be/x', 'ga');
        $this->assertLastRequest('POST', '/source', array('url' => 'https://youtu.be/x', 'lang' => 'ga'));

        $this->http->queueJson(array('id' => 'me1', 'state' => 'pending'));
        $this->client->transcribeUrl('https://youtu.be/x', 'ga');
        $this->assertLastRequest(
            'POST', '/media/transcribe-url', array('url' => 'https://youtu.be/x', 'lang' => 'ga')
        );
    }

    public function testToggleSourceMonitoring()
    {
        $this->http->queueJson(array('id' => 'so1', 'monitoring' => true));
        $this->assertTrue($this->client->toggleSourceMonitoring('so1', true));
        $this->assertLastRequest(
            'PATCH', '/source/monitoring', array('source_id' => 'so1', 'enabled' => 'true')
        );

        // false must really be sent: leaving it out would flip the status.
        $this->http->queueJson(array('id' => 'so1', 'monitoring' => false));
        $this->assertFalse($this->client->toggleSourceMonitoring('so1', false));
        $this->assertLastRequest(
            'PATCH', '/source/monitoring', array('source_id' => 'so1', 'enabled' => 'false')
        );

        $this->http->queueJson(array('id' => 'so1', 'monitoring' => true));
        $this->assertTrue($this->client->toggleSourceMonitoring('so1'));
        $this->assertLastRequest('PATCH', '/source/monitoring', array('source_id' => 'so1'));
    }

    public function testToggleSourceMonitoringFreePlanLimit()
    {
        $this->http->queueJson(array('error' => 'You are on the free plan.'), 403);
        $this->expectException(AuthenticationException::class);
        $this->client->toggleSourceMonitoring('so1', true);
    }

    public function testStartSourceDownload()
    {
        $this->http->queueJson($this->downloadData('pending'));

        $download = $this->client->startSourceDownload('so1', 5);

        $this->assertSame('so1', $download->sourceId);
        $this->assertSame('pending', $download->state);
        $this->assertNull($download->addedMedia);
        $this->assertNull($download->failedUrls);
        $this->assertSame('2026-12-14T10:00:00', $download->createdAt);
        $this->assertNull($download->startedAt);
        $this->assertNull($download->finishedAt);
        $this->assertSame($this->downloadData('pending'), $download->raw);
        $this->assertLastRequest('POST', '/source/download', array('source_id' => 'so1', 'dir_id' => '5'));
    }

    public function testStartSourceDownloadQuotaUsedUp()
    {
        $this->http->queueJson(array('error' => 'Quota used up.'), 429);
        $this->expectException(RateLimitException::class);
        $this->client->startSourceDownload('so1');
    }

    public function testGetSourceDownloadStates()
    {
        // state => [isFinished, isFailed]
        $states = array(
            Languages::SOURCE_DOWNLOAD_STATE_PENDING => array(false, false),
            Languages::SOURCE_DOWNLOAD_STATE_DOWNLOADING => array(false, false),
            Languages::SOURCE_DOWNLOAD_STATE_FINISHED => array(true, false),
            Languages::SOURCE_DOWNLOAD_STATE_ERROR => array(true, true),
        );
        foreach ($states as $state => $expected) {
            $this->http->queueJson($this->downloadData($state));
            $download = $this->client->getSourceDownload('so1');
            $this->assertSame($state, $download->state);
            $this->assertSame($expected, array($download->isFinished(), $download->isFailed()), $state);
            $this->assertLastRequest('GET', '/source/download', array('source_id' => 'so1'));
        }
    }

    public function testSourceDownloadPassesServerValuesThrough()
    {
        // The server does not specify these types, so they must not be cast or defaulted.
        foreach (array(0, 12, array(), array('https://youtu.be/x'), '[]') as $value) {
            $this->http->queueJson(
                array('added_media' => $value, 'failed_urls' => $value) + $this->downloadData('finished')
            );
            $download = $this->client->getSourceDownload('so1');
            $this->assertSame($value, $download->addedMedia);
            $this->assertSame($value, $download->failedUrls);
        }
    }

    public function testGetSourceDownloadNotFound()
    {
        $this->http->queueJson(array('error' => 'No full download.'), 404);
        $this->expectException(NotFoundException::class);
        $this->client->getSourceDownload('so1');
    }

    public function testCreateDigest()
    {
        $this->http->queueJson(array(
            'id' => 'me1',
            'state' => 'pending',
            'digest_id' => 'dg1',
            'digest_state' => 'pending',
        ));

        $digest = $this->client->createDigest(
            'https://youtu.be/x', 'en', 5, 'detailed', 'Who is speaking?', 'xx'
        );

        $this->assertSame('me1', $digest->id);
        $this->assertSame('pending', $digest->state);
        $this->assertSame('dg1', $digest->digestId);
        $this->assertSame('pending', $digest->digestState);
        $this->assertNull($digest->detail);
        $this->assertNull($digest->question);
        $this->assertNull($digest->language);
        $this->assertNull($digest->transcriptionProgress);
        $this->assertNull($digest->summary);
        $this->assertNull($digest->answer);
        $this->assertNull($digest->error);
        $this->assertFalse($digest->isFinished());

        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertSame('/digest', parse_url($call['url'], PHP_URL_PATH));
        parse_str(parse_url($call['url'], PHP_URL_QUERY), $query);
        $this->assertSame(array(
            'url' => 'https://youtu.be/x',
            'lang' => 'en',
            'dir_id' => '5',
            'detail' => 'detailed',
            'question' => 'Who is speaking?',
            // Not in Languages::SUPPORTED; the server validates answer_lang.
            'answer_lang' => 'xx',
        ), $query);
    }

    public function testCreateDigestOmitsDefaults()
    {
        $this->http->queueJson(array('id' => 'me1', 'digest_id' => 'dg1'));
        $this->client->createDigest('https://youtu.be/x');

        parse_str(parse_url($this->http->lastCall()['url'], PHP_URL_QUERY), $query);
        $this->assertSame(array('url' => 'https://youtu.be/x'), $query);
    }

    public function testCreateDigestRejectsBadLangAndDetail()
    {
        try {
            $this->client->createDigest('https://youtu.be/x', 'xx');
            $this->fail('Expected a BadRequestException.');
        } catch (BadRequestException $e) {
            $this->assertStringContainsString("'xx'", $e->getMessage());
        }
        try {
            $this->client->createDigest('https://youtu.be/x', null, null, 'huge');
            $this->fail('Expected a BadRequestException.');
        } catch (BadRequestException $e) {
            $this->assertSame(array('brief', 'detailed'), $e->getDetails());
        }
        $this->assertSame(array(), $this->http->calls);
    }

    public function testCreateDigestUnsupportedAnswerLang()
    {
        $this->http->queueJson(array(
            'error' => 'This answer language is not supported.',
            'supported_languages' => array('en', 'ga'),
        ), 400);
        try {
            $this->client->createDigest('https://youtu.be/x', null, null, 'brief', null, 'yue');
            $this->fail('Expected a BadRequestException.');
        } catch (BadRequestException $e) {
            $this->assertSame(array('en', 'ga'), $e->getDetails());
        }
    }

    public function testCreateDigestErrorKeyOn200Throws()
    {
        $this->http->queueJson(array('error' => "This URL isn't supported or may be private."), 200);
        $this->expectException(GastonApiException::class);
        $this->client->createDigest('http://x');
    }

    public function testGetDigestPending()
    {
        $this->http->queueJson(array(
            'id' => 'me1',
            'state' => 'uploaded',
            'digest_id' => 'dg1',
            'digest_state' => 'pending',
            'detail' => 'brief',
            'question' => null,
            'custom_email' => null,
            'transcription_progress' => 40,
        ));

        $digest = $this->client->getDigest('dg1');

        $this->assertSame('uploaded', $digest->state);
        $this->assertSame('pending', $digest->digestState);
        $this->assertSame('brief', $digest->detail);
        $this->assertSame(40, $digest->transcriptionProgress);
        $this->assertNull($digest->summary);
        $this->assertFalse($digest->isReady());
        $this->assertFalse($digest->isFailed());
        $this->assertFalse($digest->isFinished());

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('/digest', parse_url($call['url'], PHP_URL_PATH));
        $this->assertSame('digest_id=dg1', parse_url($call['url'], PHP_URL_QUERY));
        $this->assertSame('gapi-test', $call['headers']['token']);
    }

    public function testGetDigestReadyWithoutAnswer()
    {
        $this->http->queueJson(array(
            'id' => 'me1',
            'state' => 'transcribed',
            'digest_id' => 'dg1',
            'digest_state' => 'ready',
            'detail' => 'detailed',
            'question' => null,
            'language' => 'en',
            'summary' => array(
                'text' => 'It is about bees [S1-S2].',
                'citations' => array(array(
                    'marker' => '[S1-S2]',
                    'title' => 'Bees',
                    'sentence_ids' => array(1, 2),
                    'start' => 0.5,
                    'end' => 7.25,
                )),
            ),
        ));

        $digest = $this->client->getDigest('dg1');

        $this->assertTrue($digest->isReady());
        $this->assertTrue($digest->isFinished());
        $this->assertFalse($digest->isFailed());
        $this->assertSame('en', $digest->language);
        $this->assertSame('It is about bees [S1-S2].', $digest->summary->text);
        $this->assertNull($digest->summary->error);
        $this->assertCount(1, $digest->summary->citations);
        $citation = $digest->summary->citations[0];
        $this->assertSame('[S1-S2]', $citation->marker);
        $this->assertSame('Bees', $citation->title);
        $this->assertSame(array(1, 2), $citation->sentenceIds);
        $this->assertSame(0.5, $citation->start);
        $this->assertSame(7.25, $citation->end);
        $this->assertNull($digest->answer);
        $this->assertSame('ready', $digest->raw['digest_state']);
    }

    public function testGetDigestReadyWithAnswer()
    {
        $this->http->queueJson(array(
            'digest_id' => 'dg1',
            'digest_state' => 'ready',
            'question' => 'Who?',
            'language' => 'en',
            'summary' => array('text' => 'Summary.', 'citations' => array()),
            'answer' => array(
                'text' => 'Alice [S3].',
                'citations' => array(array(
                    'marker' => '[S3]', 'title' => null, 'sentence_ids' => array(3), 'start' => null, 'end' => null,
                )),
            ),
        ));

        $digest = $this->client->getDigest('dg1');

        $this->assertSame('Who?', $digest->question);
        $this->assertSame(array(), $digest->summary->citations);
        $this->assertSame('Alice [S3].', $digest->answer->text);
        $this->assertNull($digest->answer->error);
        $this->assertSame(array(3), $digest->answer->citations[0]->sentenceIds);
        $this->assertNull($digest->answer->citations[0]->start);
    }

    public function testGetDigestReadyWithFailedAnswer()
    {
        $this->http->queueJson(array(
            'digest_id' => 'dg1',
            'digest_state' => 'ready',
            'question' => 'Who?',
            'language' => 'en',
            'summary' => array('text' => 'Summary.', 'citations' => array()),
            'answer' => array('text' => null, 'citations' => array(), 'error' => 'model unavailable'),
        ));

        $digest = $this->client->getDigest('dg1');

        $this->assertTrue($digest->isReady());
        $this->assertFalse($digest->isFailed());
        $this->assertSame('Summary.', $digest->summary->text);
        $this->assertNull($digest->answer->text);
        $this->assertSame('model unavailable', $digest->answer->error);
        $this->assertNull($digest->error);
    }

    public function testGetDigestErrorOn200ReturnsDigest()
    {
        $this->http->queueJson(array(
            'id' => 'me1',
            'state' => 'error',
            'digest_id' => 'dg1',
            'digest_state' => 'error',
            'detail' => 'brief',
            'error' => 'media processing failed',
        ), 200);

        $digest = $this->client->getDigest('dg1');

        $this->assertTrue($digest->isFailed());
        $this->assertTrue($digest->isFinished());
        $this->assertFalse($digest->isReady());
        $this->assertSame('media processing failed', $digest->error);
        $this->assertNull($digest->summary);
    }

    public function testGetDigestAiDisabled()
    {
        $this->http->queueJson(array('error' => 'AI features are disabled for this account.'), 403);
        $this->expectException(AuthenticationException::class);
        $this->client->getDigest('dg1');
    }

    public function testGetDigestNotFound()
    {
        $this->http->queueJson(array('error' => "Digest 'dg1' not found."), 404);
        $this->expectException(NotFoundException::class);
        $this->client->getDigest('dg1');
    }

    public function testWaitForDigestPollsUntilFinished()
    {
        $this->http
            ->queueJson(array('digest_id' => 'dg1', 'digest_state' => 'pending'))
            ->queueJson(array('digest_id' => 'dg1', 'digest_state' => 'generating'))
            ->queueJson(array('digest_id' => 'dg1', 'digest_state' => 'error', 'error' => 'boom'));

        $digest = $this->client->waitForDigest('dg1', 5.0, 0.0);

        $this->assertTrue($digest->isFailed());
        $this->assertSame('boom', $digest->error);
        $this->assertCount(3, $this->http->calls);
    }

    public function testWaitForDigestTimesOut()
    {
        for ($i = 0; $i < 3; $i++) {
            $this->http->queueJson(array('digest_id' => 'dg1', 'digest_state' => 'generating'));
        }
        try {
            $this->client->waitForDigest('dg1', 0.05, 0.03);
            $this->fail('Expected a GastonException.');
        } catch (GastonException $e) {
            $this->assertNotInstanceOf(GastonApiException::class, $e);
            $this->assertStringContainsString('generating', $e->getMessage());
        }
    }

    /** @var string[] Temporary directories removed in tearDown(). */
    private $tempDirs = array();

    /**
     * @return array A source as sent by the API.
     */
    private function sourceData()
    {
        return array(
            'id' => 'so1',
            'title' => 'Bees',
            'type' => 'youtube',
            'thumbnail' => 'https://cdn/x.jpg',
            'language' => null,
            'can_monitor' => true,
            'monitoring' => false,
            'media_count' => 3,
            'last_published_at' => '2026-12-01T10:00:00',
        );
    }

    /**
     * @return array A source download as sent by the API.
     */
    private function downloadData($state)
    {
        return array(
            'source_id' => 'so1',
            'state' => $state,
            'added_media' => null,
            'failed_urls' => null,
            'created_at' => '2026-12-14T10:00:00',
            'started_at' => null,
            'finished_at' => null,
        );
    }

    private function assertLastRequest($method, $path, array $query)
    {
        $call = $this->http->lastCall();
        $this->assertSame($method, $call['method']);
        $this->assertSame($path, parse_url($call['url'], PHP_URL_PATH));
        parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $sent);
        $this->assertSame($query, $sent);
        $this->assertSame('gapi-test', $call['headers']['token']);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach ($this->listDir($dir) as $file) {
                unlink($dir . '/' . $file);
            }
            rmdir($dir);
        }
    }

    private function makeTempDir()
    {
        $dir = sys_get_temp_dir() . '/gaston-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private function listDir($dir)
    {
        return array_values(array_diff(scandir($dir), array('.', '..')));
    }
}
