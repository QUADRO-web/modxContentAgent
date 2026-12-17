<?php

namespace ContentAgent\ContentBlocks;

final class NodeList
{
    public string $ref = '';
    /** @var Node[] */
    public array $items = [];

    public function __construct(public readonly string $kind, public readonly ?Node $owner = null, public readonly string $column = '')
    {
    }

    public function insert(Node $node, int $index): void
    {
        array_splice($this->items, max(0, min($index, count($this->items))), 0, [$node]);
        $node->parent = $this;
    }

    public function add(Node $node): void
    {
        $this->insert($node, count($this->items));
    }

    public function remove(Node $node): void
    {
        $this->items = array_values(array_filter($this->items, static fn (Node $n) => $n !== $node));
        $node->parent = null;
    }

    public function indexOf(Node $node): int
    {
        return (int) array_search($node, $this->items, true);
    }

    public function export(): array
    {
        return array_map(static fn (Node $node) => $node->export(), $this->items);
    }
}
