<?php

namespace StreamsSro\Gaston\Model;

/**
 * Result of adding a source (POST /source).
 */
class SourceResult
{
    /** @var Source */
    public $source;

    /** @var TranscribeResult The media item the source was added by, queued for transcription. */
    public $media;

    /** @var array The original decoded payload. */
    public $raw;

    /**
     * @param array $data
     * @return self
     */
    public static function fromArray(array $data)
    {
        $self = new self();
        $self->source = Source::fromArray(isset($data['source']) ? $data['source'] : array());
        $self->media = TranscribeResult::fromArray(isset($data['media']) ? $data['media'] : array());
        $self->raw = $data;
        return $self;
    }
}
