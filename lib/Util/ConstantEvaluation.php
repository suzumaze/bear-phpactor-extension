<?php

declare(strict_types=1);

namespace Suzumaze\BearPhpactor\Util;

/**
 * What {@see StaticConstantExpression} made of an expression: a value, or the reason it was not read.
 *
 * A value is a string, an int or an array of those (string keys only). `origins` says, for an array, where each
 * of its keys is written: the class, the file, the byte offset of the array element and its line, which is how
 * a part of a layout that came from another class's constant is still pointed at where it is written.
 */
final readonly class ConstantEvaluation
{
    /**
     * @param string|int|array<string,mixed>|null $value
     * @param array<string,array{class:string,file:string,byteStart:int,line:int}>|null $origins keys of an array value
     * @param string|null $refusal why the expression was not evaluated: a stable word, then `: ` and what it is about
     * @param bool $notFound the constant is declared nowhere in the classes searched (not "could not be read")
     * @param string|null $declaredIn the class a looked-up constant is declared in
     */
    private function __construct(
        public string|int|array|null $value,
        public ?array $origins,
        public ?string $refusal,
        public bool $notFound = false,
        public ?string $declaredIn = null,
    ) {
    }

    /**
     * @param string|int|array<string,mixed> $value
     * @param array<string,array{class:string,file:string,byteStart:int,line:int}>|null $origins
     */
    public static function of(string|int|array $value, ?array $origins = null, ?string $declaredIn = null): self
    {
        return new self($value, $origins, null, false, $declaredIn);
    }

    public static function refused(string $refusal, bool $notFound = false): self
    {
        return new self(null, null, $refusal, $notFound);
    }

    public function resolved(): bool
    {
        return $this->refusal === null;
    }

    /** The value as a string, or null when it is not one (an int does not count: no `src` or `uri` is a number) */
    public function string(): ?string
    {
        return is_string($this->value) ? $this->value : null;
    }

    /** @return array<string,mixed>|null */
    public function array(): ?array
    {
        return is_array($this->value) ? $this->value : null;
    }

    public function withDeclaredIn(string $class): self
    {
        return new self($this->value, $this->origins, $this->refusal, $this->notFound, $class);
    }
}
