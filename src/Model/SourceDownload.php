<?php

namespace StreamsSro\Gaston\Model;

use StreamsSro\Gaston\Languages;

/**
 * A full download of a source (POST /source/download, GET /source/download).
 */
class SourceDownload
{
    /** @var string|null The id of the source; a download has no id of its own. */
    public $sourceId;

    /** @var string|null See the Languages::SOURCE_DOWNLOAD_STATE_* constants. */
    public $state;

    /** @var mixed|null Media added to your library so far, exactly as reported by the server. */
    public $addedMedia;

    /** @var mixed|null URLs that could not be downloaded, exactly as reported by the server. */
    public $failedUrls;

    /** @var mixed|null */
    public $createdAt;

    /** @var mixed|null */
    public $startedAt;

    /** @var mixed|null */
    public $finishedAt;

    /** @var array The original decoded payload. */
    public $raw;

    /**
     * @param array $data
     * @return self
     */
    public static function fromArray(array $data)
    {
        $self = new self();
        $self->sourceId = isset($data['source_id']) ? $data['source_id'] : null;
        $self->state = isset($data['state']) ? $data['state'] : null;
        $self->addedMedia = isset($data['added_media']) ? $data['added_media'] : null;
        $self->failedUrls = isset($data['failed_urls']) ? $data['failed_urls'] : null;
        $self->createdAt = isset($data['created_at']) ? $data['created_at'] : null;
        $self->startedAt = isset($data['started_at']) ? $data['started_at'] : null;
        $self->finishedAt = isset($data['finished_at']) ? $data['finished_at'] : null;
        $self->raw = $data;
        return $self;
    }

    /**
     * Whether the download as a whole failed.
     *
     * @return bool
     */
    public function isFailed()
    {
        return $this->state === Languages::SOURCE_DOWNLOAD_STATE_ERROR;
    }

    /**
     * Whether the download reached a final state (including a failure) and
     * polling can stop.
     *
     * @return bool
     */
    public function isFinished()
    {
        return $this->state === Languages::SOURCE_DOWNLOAD_STATE_FINISHED || $this->isFailed();
    }
}
