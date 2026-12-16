<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_redirects_to_the_orbit_admin_entry_point(): void
    {
        $this->get('/')->assertRedirect(route('orbit.admin.landing'));
        $this->get(route('orbit.admin.landing'))->assertRedirect(route('orbit.admin.login'));
        $this->get(route('orbit.admin.login'))->assertOk()->assertViewIs('orbit-admin.login');
    }
}
