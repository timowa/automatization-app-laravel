<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_home_requires_authentication_and_redirects_admin_to_agents(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/login');
        $this->withSession(['is_admin' => true])->get('/')->assertRedirect('/agents');
    }
}
