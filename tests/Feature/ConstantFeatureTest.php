<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConstantFeatureTest extends TestCase
{
    private string $resource = '/api/constants';

    #[Test]
    public function test_get_activity_log_types(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/activity-log-type");

        $response->assertOk();
    }

    #[Test]
    public function test_get_app_platforms(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/app-platform");

        $response->assertOk();
    }

    #[Test]
    public function test_get_device_os(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/device-os");

        $response->assertOk();
    }

    #[Test]
    public function test_get_device_types(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/device-type");

        $response->assertOk();
    }

    #[Test]
    public function test_get_spreadsheet_reader_types(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/spreadsheet-reader-type");

        $response->assertOk();
    }

    #[Test]
    public function test_get_user_roles(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/user-role");

        $response->assertOk();
    }
}
