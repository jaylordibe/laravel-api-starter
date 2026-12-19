<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Requests\ActivityLogFilterRequest;
use App\Http\Requests\AppVersionFilterRequest;
use App\Http\Requests\BaseRequest;
use App\Http\Requests\DeviceTokenFilterRequest;
use App\Http\Requests\UserFilterRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Every list endpoint accepts exactly its Request's sortable fields — each one must run against the
 * real database — and answers anything outside the query envelope's allowlists with the 400 envelope.
 */
class ListQueryEnvelopeFeatureTest extends TestCase
{
    /**
     * @return array<string, array{string, class-string<BaseRequest>}>
     */
    public static function listEndpoints(): array
    {
        return [
            'activity logs' => ['/api/activity-logs', ActivityLogFilterRequest::class],
            'app versions' => ['/api/app-versions', AppVersionFilterRequest::class],
            'device tokens' => ['/api/device-tokens', DeviceTokenFilterRequest::class],
            'users' => ['/api/users', UserFilterRequest::class],
        ];
    }

    /**
     * The sortable fields a Request declares, read from the Request so the list has one source.
     *
     * @param  class-string<BaseRequest>  $requestClass
     * @return array<int, string>
     */
    private function sortableFieldsOf(string $requestClass): array
    {
        return (new ReflectionClassConstant($requestClass, 'SORTABLE_FIELDS'))->getValue();
    }

    #[Test]
    #[DataProvider('listEndpoints')]
    public function every_sortable_field_sorts_in_both_directions(string $path, string $requestClass): void
    {
        $this->actingAsSystemAdmin();

        foreach ($this->sortableFieldsOf($requestClass) as $sortField) {
            foreach (['asc', 'desc'] as $sortDirection) {
                $this
                    ->get("{$path}?sortField={$sortField}&sortDirection={$sortDirection}")
                    ->assertOk()
                    ->assertJsonStructure(['data', 'links', 'meta']);
            }
        }
    }

    #[Test]
    #[DataProvider('listEndpoints')]
    public function anything_outside_the_envelope_is_rejected(string $path, string $requestClass): void
    {
        self::assertNotContains('password', $this->sortableFieldsOf($requestClass));
        $this->actingAsSystemAdmin();
        $rejections = [
            'sortField=password' => ['sortField', 'The requested sort field is not supported.'],
            'sortField='.urlencode('id desc, created_at') => ['sortField', 'The requested sort field is not supported.'],
            'sortDirection=sideways' => ['sortDirection', 'The sort direction must be asc or desc.'],
            'columns=id' => ['columns', 'Column selection is not supported.'],
            'relations=createdByUser' => ['relations', 'The requested relation is not supported.'],
        ];

        foreach ($rejections as $query => [$field, $message]) {
            $this
                ->get("{$path}?{$query}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field => $message]);
        }
    }
}
