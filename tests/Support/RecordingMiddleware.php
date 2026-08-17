<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Shared\Deletion\Middleware\DeletionMiddlewareInterface;

/**
 * Дубль middleware: пишет, какие хуки его дернули, и умеет упасть на заданном хуке.
 *
 * Мок PHPUnit тут не подходит. Оркестратор в notify() ловит любой Throwable, а нарушение
 * ожиданий мока PHPUnit сообщает как раз исключением - то есть его съест ровно тот код,
 * который мы и проверяем. Тест в итоге упадет на verify() в teardown, а не там, где сломалось.
 */
final class RecordingMiddleware implements DeletionMiddlewareInterface
{
    /** @var list<string> имена вызванных хуков по порядку */
    public array $calls = [];

    public bool $supportsCalled = false;

    /**
     * @param string|null $hookToFail    имя хука, на котором надо бросить исключение
     * @param bool        $supportsValue что вернет supports()
     */
    public function __construct(
        private readonly ?string $hookToFail = null,
        private readonly bool $supportsValue = true,
    ) {
    }

    public function supports(string $entityClass): bool
    {
        $this->supportsCalled = true;

        return $this->supportsValue;
    }

    public function beforeDetachRelations(string $parentClass, string $childClass, array $childIds, array $relation, object $root): void
    {
        $this->record(__FUNCTION__);
    }

    public function afterDetachRelations(string $parentClass, string $childClass, array $childIds, array $relation, object $root): void
    {
        $this->record(__FUNCTION__);
    }

    public function beforeDeleteChildren(string $childClass, array $childIds, object $root): void
    {
        $this->record(__FUNCTION__);
    }

    public function afterDeleteChildren(string $childClass, array $childIds, object $root): void
    {
        $this->record(__FUNCTION__);
    }

    public function beforeDeleteRoot(object $root): void
    {
        $this->record(__FUNCTION__);
    }

    public function afterDeleteRoot(object $root): void
    {
        $this->record(__FUNCTION__);
    }

    private function record(string $hook): void
    {
        $this->calls[] = $hook;

        if ($hook === $this->hookToFail) {
            throw new RuntimeException('middleware упал на ' . $hook);
        }
    }
}
