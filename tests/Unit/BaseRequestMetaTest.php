<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Requests\ActivityLogFilterRequest;
use App\Http\Requests\BaseRequest;
use App\Http\Requests\GenericRequest;
use App\Http\Requests\UserFilterRequest;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The query envelope (relations, columns, sort) is client input that reaches Eloquent. Only values a
 * request explicitly allows may pass; everything else is rejected here, before any query is built.
 */
class BaseRequestMetaTest extends TestCase
{
    /**
     * Build a request of the given class carrying the given query.
     *
     * @param  class-string<BaseRequest>  $requestClass
     * @param  array<string, mixed>  $query
     */
    private function makeRequest(string $requestClass, array $query): BaseRequest
    {
        return $requestClass::create('/', 'GET', $query);
    }

    /**
     * Assert that reading the value fails validation on the given field with the given message.
     */
    private function assertRejected(callable $read, string $field, string $message): void
    {
        try {
            $read();
        } catch (ValidationException $exception) {
            self::assertSame([$field => [$message]], $exception->errors());

            return;
        }

        self::fail("Expected a ValidationException: {$message}");
    }

    #[Test]
    public function no_relations_are_loaded_when_none_are_requested(): void
    {
        self::assertSame([], $this->makeRequest(GenericRequest::class, [])->getRelations());
        self::assertSame([], $this->makeRequest(GenericRequest::class, ['relations' => ''])->getRelations());
        self::assertSame([], $this->makeRequest(GenericRequest::class, ['relations' => []])->getRelations());
    }

    #[Test]
    public function an_allowed_relation_is_returned_by_name(): void
    {
        self::assertSame(['causer'], $this->makeRequest(ActivityLogFilterRequest::class, ['relations' => 'causer'])->getRelations());
        self::assertSame(['causer'], $this->makeRequest(ActivityLogFilterRequest::class, ['relations' => ['causer']])->getRelations());
        self::assertSame(['causer'], $this->makeRequest(ActivityLogFilterRequest::class, ['relations' => 'causer|causer'])->getRelations());
    }

    /**
     * @return array<string, array{class-string<BaseRequest>, mixed}>
     */
    public static function disallowedRelations(): array
    {
        return [
            'real relation, not allowed by default' => [GenericRequest::class, 'createdByUser'],
            'real relation, not allowed for users' => [UserFilterRequest::class, 'roles'],
            'unknown name' => [ActivityLogFilterRequest::class, 'doesNotExist'],
            'model method that is not a relation' => [ActivityLogFilterRequest::class, 'save'],
            'another model method' => [GenericRequest::class, 'newQuery'],
            'nested path' => [ActivityLogFilterRequest::class, 'causer.roles'],
            'column suffix' => [ActivityLogFilterRequest::class, 'causer:id,email'],
            'column suffix with an alias' => [GenericRequest::class, 'createdByUser:id,password as address'],
            'case variant' => [ActivityLogFilterRequest::class, 'Causer'],
            'allowed name padded' => [ActivityLogFilterRequest::class, ' causer'],
            'one bad name among good ones' => [ActivityLogFilterRequest::class, 'causer|subject'],
            'empty segment' => [ActivityLogFilterRequest::class, 'causer|'],
            'array with a non-string' => [ActivityLogFilterRequest::class, [['causer']]],
            'keyed array' => [ActivityLogFilterRequest::class, ['causer' => 'save']],
        ];
    }

    #[Test]
    #[DataProvider('disallowedRelations')]
    public function a_relation_outside_the_allowlist_is_rejected(string $requestClass, mixed $relations): void
    {
        $request = $this->makeRequest($requestClass, ['relations' => $relations]);

        $this->assertRejected(fn () => $request->getRelations(), 'relations', 'The requested relation is not supported.');
        $this->assertRejected(fn () => $request->getMetaData(), 'relations', 'The requested relation is not supported.');
    }

    #[Test]
    public function all_columns_are_selected_when_none_are_requested(): void
    {
        self::assertSame(['*'], $this->makeRequest(GenericRequest::class, [])->getColumns());
        self::assertSame(['*'], $this->makeRequest(GenericRequest::class, [])->getMetaData()->columns);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function columnSelections(): array
    {
        return [
            'single column' => ['id'],
            'pipe-separated' => ['id|email'],
            'aliased expression' => ['password as address'],
            'array' => [['id']],
        ];
    }

    #[Test]
    #[DataProvider('columnSelections')]
    public function column_selection_is_rejected(mixed $columns): void
    {
        $request = $this->makeRequest(UserFilterRequest::class, ['columns' => $columns]);

        $this->assertRejected(fn () => $request->getColumns(), 'columns', 'Column selection is not supported.');
        $this->assertRejected(fn () => $request->getMetaData(), 'columns', 'Column selection is not supported.');
    }

    #[Test]
    public function sorting_defaults_to_newest_first(): void
    {
        $meta = $this->makeRequest(GenericRequest::class, [])->getMetaData();

        self::assertSame('created_at', $meta->sortField);
        self::assertSame('desc', $meta->sortDirection);

        $blank = $this->makeRequest(GenericRequest::class, ['sortField' => '', 'sortDirection' => ''])->getMetaData();

        self::assertSame('created_at', $blank->sortField);
        self::assertSame('desc', $blank->sortDirection);
    }

    #[Test]
    public function an_allowed_sort_field_and_direction_are_accepted(): void
    {
        $meta = $this->makeRequest(UserFilterRequest::class, ['sortField' => 'last_name', 'sortDirection' => 'ASC'])->getMetaData();

        self::assertSame('last_name', $meta->sortField);
        self::assertSame('asc', $meta->sortDirection);
    }

    /**
     * @return array<string, array{class-string<BaseRequest>, mixed}>
     */
    public static function disallowedSortFields(): array
    {
        return [
            'hidden column' => [UserFilterRequest::class, 'password'],
            'column of another resource' => [GenericRequest::class, 'last_name'],
            'unknown column' => [UserFilterRequest::class, 'doesNotExist'],
            'qualified column' => [UserFilterRequest::class, 'users.last_name'],
            'expression' => [UserFilterRequest::class, 'last_name desc, id'],
            'array' => [UserFilterRequest::class, ['last_name']],
        ];
    }

    #[Test]
    #[DataProvider('disallowedSortFields')]
    public function a_sort_field_outside_the_allowlist_is_rejected(string $requestClass, mixed $sortField): void
    {
        $request = $this->makeRequest($requestClass, ['sortField' => $sortField]);

        $this->assertRejected(fn () => $request->getSortField(), 'sortField', 'The requested sort field is not supported.');
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidSortDirections(): array
    {
        return [
            'unknown word' => ['sideways'],
            'expression' => ['desc, id'],
            'array' => [['desc']],
        ];
    }

    #[Test]
    #[DataProvider('invalidSortDirections')]
    public function a_sort_direction_other_than_asc_or_desc_is_rejected(mixed $sortDirection): void
    {
        $request = $this->makeRequest(GenericRequest::class, ['sortDirection' => $sortDirection]);

        $this->assertRejected(fn () => $request->getSortDirection(), 'sortDirection', 'The sort direction must be asc or desc.');
    }

    #[Test]
    public function a_write_ignores_relations_columns_and_sorting(): void
    {
        $meta = UserFilterRequest::create('/', 'POST', ['relations' => 'tokens', 'columns' => 'x', 'sortField' => 'password'])->getMetaData();

        self::assertSame([], $meta->relations);
        self::assertSame(['*'], $meta->columns);
        self::assertSame('created_at', $meta->sortField);
    }
}
