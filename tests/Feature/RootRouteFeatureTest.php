<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RootRouteFeatureTest extends TestCase
{
    #[Test]
    public function it_redirects_to_the_configured_frontend(): void
    {
        config()->set('custom.app_frontend_url', 'https://app.example.test');

        $this->get('/')->assertRedirect('https://app.example.test');
    }

    #[Test]
    public function it_answers_not_found_when_no_frontend_is_configured(): void
    {
        config()->set('custom.app_frontend_url', null);

        $this->get('/')->assertNotFound();
    }

    #[Test]
    public function it_answers_not_found_when_the_frontend_url_is_empty(): void
    {
        // `APP_FRONTEND_URL=` in an env file resolves to an empty string, not null.
        config()->set('custom.app_frontend_url', '');

        $this->get('/')->assertNotFound();
    }
}
