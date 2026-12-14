<?php

namespace StreamsSro\Gaston\Model;

/**
 * A page of sources (GET /source/list).
 *
 * Iterable and countable over hydrated {@see Source} objects. The original
 * decoded payload is still available via {@see $raw}.
 */
class SourceList implements \IteratorAggregate, \Countable
{
    /** @var Source[] */
    public $sources;

    /** @var int */
    public $total;

    /** @var int */
    public $pages;

    /** @var array The original decoded payload. */
    public $raw;

    /**
     * @param array $data
     * @return self
     */
    public static function fromArray(array $data)
    {
        $self = new self();
        $sources = array();
        if (!empty($data['sources'])) {
            foreach ($data['sources'] as $item) {
                $sources[] = Source::fromArray($item);
            }
        }
        $self->sources = $sources;
        $self->total = isset($data['total']) ? (int) $data['total'] : 0;
        $self->pages = isset($data['pages']) ? (int) $data['pages'] : 0;
        $self->raw = $data;
        return $self;
    }

    /**
     * @return \ArrayIterator
     */
    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        return new \ArrayIterator($this->sources);
    }

    /**
     * @return int
     */
    #[\ReturnTypeWillChange]
    public function count()
    {
        return count($this->sources);
    }
}
