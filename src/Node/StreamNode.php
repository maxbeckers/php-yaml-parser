<?php

namespace MaxBeckers\YamlParser\Node;

final readonly class StreamNode
{
    /**
     * @param list<DocumentNode> $documents
     */
    public function __construct(public array $documents)
    {
        if (!array_is_list($this->documents)) {
            throw new \InvalidArgumentException('Stream documents must be a list.');
        }
        foreach ($this->documents as $document) {
            if (!$document instanceof DocumentNode) {
                throw new \InvalidArgumentException('Every stream item must be a document node.');
            }
        }
    }
}
