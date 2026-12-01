<?php

declare(strict_types=1);

namespace Octant\Edit;

use Octant\Workspace\FileNode;

/**
 * Część edytora wtyczki obsługująca `mutate()`: zmianę natywnego drzewa parsera w miejscu
 * i wydruk zachowujący formatowanie (dokument 03, rozdziały 4.5 i 5.2, technika b).
 */
interface TreeMutator
{
    public function mutation(FileNode $file): MutationSession;
}
