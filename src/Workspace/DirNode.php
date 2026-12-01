<?php

declare(strict_types=1);

namespace Octant\Workspace;

use Octant\Range;
use Octant\Tree\TreeNode;
use Octant\Attr;
use Octant\Schema\Names;

final class DirNode extends TreeNode
{
    /** Rola listy wpisów katalogu; pliki i podkatalogi stoją na jednej liście w kolejności bajtowej nazw. */
    public const ENTRIES = 'entries';

    public function __construct(
        public readonly string $path,
    ) {
        $name = basename($path);
        parent::__construct(
            'dir',
            $name,
            str_starts_with($name, '.') ? ['hidden' => true] : [],
            ['path' => $path, 'depth' => substr_count($path, '/') + 1],
            new Range(0, 0, 0, 0, 0, 0),
        );
        $this->fullName = $path;
        $this->boundary = true;
    }

    public function attr(Attr|string $key): mixed
    {
        return match (Names::of($key)) {
            'line', 'lines', 'text', 'lang' => null,
            default => parent::attr($key),
        };
    }
}
