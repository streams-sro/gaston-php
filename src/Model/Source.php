<?php

namespace StreamsSro\Gaston\Model;

/**
 * A source of media: a YouTube channel, a website or your own uploads.
 */
class Source
{
    /** @var string|null */
    public $id;

    /** @var string|null */
    public $title;

    /** @var string|null See the Languages::SOURCE_TYPE_* constants. */
    public $type;

    /** @var string|null */
    public $thumbnail;

    /** @var string|null Default language of the source, if known. */
    public $language;

    /** @var bool Whether the source can be monitored and fully downloaded (YouTube channels only). */
    public $canMonitor;

    /** @var bool Whether new media of the source is added to your library automatically. */
    public $monitoring;

    /** @var int Number of media items of this source in your library (0 if it is only monitored). */
    public $mediaCount;

    /** @var mixed|null */
    public $lastPublishedAt;

    /** @var array The original decoded payload. */
    public $raw;

    /**
     * @param array $data
     * @return self
     */
    public static function fromArray(array $data)
    {
        $self = new self();
        $self->id = isset($data['id']) ? $data['id'] : null;
        $self->title = isset($data['title']) ? $data['title'] : null;
        $self->type = isset($data['type']) ? $data['type'] : null;
        $self->thumbnail = isset($data['thumbnail']) ? $data['thumbnail'] : null;
        $self->language = isset($data['language']) ? $data['language'] : null;
        $self->canMonitor = !empty($data['can_monitor']);
        $self->monitoring = !empty($data['monitoring']);
        $self->mediaCount = isset($data['media_count']) ? (int) $data['media_count'] : 0;
        $self->lastPublishedAt = isset($data['last_published_at']) ? $data['last_published_at'] : null;
        $self->raw = $data;
        return $self;
    }
}
