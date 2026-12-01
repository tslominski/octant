<?php

declare(strict_types=1);

namespace Octant\Language;

use Octant\Tree\TreeNode;

final readonly class ParseResult
{
    /**
     * @param array<string, list<TreeNode>> $roles    dzieci węzła pliku według roli
     * @param list<string>                  $errors   błędy składni, gdy pliku nie udało się sparsować
     * @param bool                          $reparsed plik sparsowany dopiero wersją maksymalną
     */
    public function __construct(
        public array $roles,
        public array $errors = [],
        public bool $reparsed = false,
    ) {
    }
}
