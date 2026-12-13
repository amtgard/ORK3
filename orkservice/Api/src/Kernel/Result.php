<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Result
{
    /** `meta` keys every list envelope carries; a route declares any others with `x-ork-list-meta` (A-1). */
    public const BASE_LIST_META = ['next_cursor', 'count'];

    private function __construct(
        public readonly string $kind,
        public readonly ?array $data = null,
        public readonly ?string $schema = null,
        public readonly ?Subject $subject = null,
        public readonly mixed $subjectOf = null,
        public readonly ?string $nextCursor = null,
        public readonly array $meta = [],
        public readonly ?string $location = null,
        public readonly ?string $etag = null,
        public readonly ?string $contentType = null,
        public readonly mixed $emit = null,
        public readonly string $filename = '',
        public readonly array $headers = []
    ) {
    }

    public static function ok(array $data, string $schema, ?Subject $subject = null): self
    {
        return new self('ok', $data, $schema, $subject);
    }

    /**
     * @param array<int,array> $items
     * @param callable|null $subjectOf maps an item to its Subject (null = Subject::none)
     */
    public static function collection(array $items, string $schema, ?string $nextCursor = null, ?callable $subjectOf = null, array $meta = []): self
    {
        return new self('collection', $items, $schema, null, $subjectOf, $nextCursor, $meta);
    }

    public static function created(array $data, string $schema, string $location, ?Subject $subject = null): self
    {
        return new self('created', $data, $schema, $subject, null, null, [], $location);
    }

    public static function noContent(): self
    {
        return new self('noContent');
    }

    public static function stream(string $contentType, callable $emit, string $filename = ''): self
    {
        return new self('stream', null, null, null, null, null, [], null, null, $contentType, $emit, $filename);
    }

    /** Returns a copy carrying the ETag. */
    public function withEtag(string $etag): self
    {
        return new self(
            $this->kind,
            $this->data,
            $this->schema,
            $this->subject,
            $this->subjectOf,
            $this->nextCursor,
            $this->meta,
            $this->location,
            $etag,
            $this->contentType,
            $this->emit,
            $this->filename,
            $this->headers
        );
    }

    /**
     * Returns a copy that adds a response header (Present merges it in). For headers a route needs
     * beyond what the kernel derives, such as `X-Robots-Tag` on the spec; never for credentials.
     */
    public function withHeader(string $name, string $value): self
    {
        return new self(
            $this->kind,
            $this->data,
            $this->schema,
            $this->subject,
            $this->subjectOf,
            $this->nextCursor,
            $this->meta,
            $this->location,
            $this->etag,
            $this->contentType,
            $this->emit,
            $this->filename,
            [$name => $value] + $this->headers
        );
    }
}
