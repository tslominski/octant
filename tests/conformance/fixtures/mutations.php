<?php

declare(strict_types=1);

// Mutacje zestawu `mutate` (tests/conformance/README.md): nazwa → domknięcie zmieniające w miejscu
// węzeł nikic/php-parser 5.x. Runner przekazuje domknięcie do Selection::mutate().

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

return [
    // Nie zmienia węzła.
    'noop' => static function (Node $node): void {
    },

    // Przypisuje nazwie nowy węzeł o tej samej wartości: wydruk pliku jest równy treści pliku.
    'same-name' => static function (Node $node): void {
        $node->name = new Identifier($node->name->toString());
    },

    'remove-static' => static function (Stmt\ClassMethod|Stmt\Property $node): void {
        $node->flags &= ~Modifiers::STATIC;
    },

    'add-final' => static function (Stmt\Class_|Stmt\ClassMethod $node): void {
        $node->flags |= Modifiers::FINAL;
    },

    'add-readonly' => static function (Stmt\Property|Stmt\Class_ $node): void {
        $node->flags |= Modifiers::READONLY;
    },

    'make-private' => static function (Stmt\ClassMethod|Stmt\Property $node): void {
        $node->flags = ($node->flags & ~Modifiers::VISIBILITY_MASK) | Modifiers::PRIVATE;
    },

    'rename-make' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        $node->name = new Identifier('make');
    },

    'param-type-float' => static function (Node\Param $node): void {
        $node->type = new Identifier('float');
    },

    'param-type-none' => static function (Node\Param $node): void {
        $node->type = null;
    },

    'return-void' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        $node->returnType = new Identifier('void');
    },

    'return-never' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        $node->returnType = new Identifier('never');
    },

    'prepend-log' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        array_unshift($node->stmts, new Stmt\Expression(
            new Expr\FuncCall(new Name('log_call'), [new Node\Arg(new Scalar\String_($node->name->toString()))]),
        ));
    },

    'append-return-null' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        $node->stmts[] = new Stmt\Return_(new Expr\ConstFetch(new Name('null')));
    },

    'drop-first-statement' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        array_shift($node->stmts);
    },

    'drop-last-statement' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        array_pop($node->stmts);
    },

    'reverse-args' => static function (Expr\FuncCall $node): void {
        $node->args = array_reverse($node->args);
    },

    'wrap-condition' => static function (Stmt\If_ $node): void {
        $node->cond = new Expr\FuncCall(new Name('is_ready'), [new Node\Arg($node->cond)]);
    },

    'string-upper' => static function (Scalar\String_ $node): void {
        $node->value = strtoupper($node->value);
    },

    'call-to-mb' => static function (Expr\FuncCall $node): void {
        $node->name = new Name('mb_' . $node->name->toString());
    },

    // Zmienia węzeł, a potem rzuca wyjątek: zmiana nie może trafić do wydruku (dokument 03, rozdział 4.5, reguła 3).
    'rename-make-then-throw' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        $node->name = new Identifier('make');

        throw new \RuntimeException('mutacja przerwana');
    },

    // Zmienia nazwę każdego węzła poza węzłem `other`, dla którego rzuca wyjątek.
    'rename-make-throw-on-other' => static function (Stmt\ClassMethod|Stmt\Function_ $node): void {
        if ($node->name->toString() === 'other') {
            throw new \RuntimeException('mutacja przerwana');
        }
        $node->name = new Identifier('make');
    },
];
