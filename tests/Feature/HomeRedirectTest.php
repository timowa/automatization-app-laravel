<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomeRedirectTest extends TestCase
{
    public function test_home_requires_authentication_and_redirects_admin_to_agents(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/login');
        $this->withSession(['is_admin' => true])->get('/')->assertRedirect('/agents');
    }
}
