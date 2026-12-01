<?php
// Zrzut węzłów nikic/php-parser 5.x dla narzędzia validate.py.
// Wejście (stdin): JSON, lista {"id": string, "version": "8.2", "code": string}.
// Wyjście: JSON, mapa id => {"errors": [string], "nodes": [{c, sl, el, s, e}]}.
// Zakres: s włącznie, e wyłącznie (endFilePos + 1), w bajtach.

declare(strict_types=1);

$autoload = getenv('OCTANT_PHP_PARSER_AUTOLOAD') ?: __DIR__ . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Brak autoload php-parser: $autoload (ustaw OCTANT_PHP_PARSER_AUTOLOAD)\n");
    exit(2);
}
require $autoload;

use PhpParser\Comment;
use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;

$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$out = [];

foreach ($input as $item) {
    $errors = [];
    $nodes = [];
    try {
        $parser = (new ParserFactory())->createForVersion(PhpVersion::fromString($item['version']));
        $handler = new Collecting();
        $stmts = $parser->parse($item['code'], $handler);
        foreach ($handler->getErrors() as $e) {
            $errors[] = $e->getMessage();
        }
        if ($stmts !== null) {
            $visitor = new class extends NodeVisitorAbstract {
                public array $nodes = [];
                private array $seen = [];

                public function enterNode(Node $node)
                {
                    $this->nodes[] = [
                        'c' => substr(get_class($node), strlen('PhpParser\\Node\\')),
                        'sl' => $node->getStartLine(),
                        'el' => $node->getEndLine(),
                        's' => $node->getStartFilePos(),
                        'e' => $node->getEndFilePos() + 1,
                    ];
                    foreach ($node->getComments() as $c) {
                        $key = $c->getStartFilePos();
                        if (isset($this->seen[$key])) {
                            continue;
                        }
                        $this->seen[$key] = true;
                        $this->nodes[] = [
                            'c' => $c instanceof Comment\Doc ? '@Doc' : '@Comment',
                            'sl' => $c->getStartLine(),
                            'el' => $c->getEndLine(),
                            's' => $c->getStartFilePos(),
                            'e' => $c->getEndFilePos() + 1,
                        ];
                    }
                    return null;
                }
            };
            $traverser = new NodeTraverser();
            $traverser->addVisitor($visitor);
            $traverser->traverse($stmts);
            $nodes = $visitor->nodes;
        }
    } catch (Error $e) {
        $errors[] = $e->getMessage();
    }
    $out[$item['id']] = ['errors' => $errors, 'nodes' => $nodes];
}

echo json_encode($out, JSON_THROW_ON_ERROR);
