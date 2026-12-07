<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    public function phpMyAdminSession(Request $request): Response
    {
        return response('', $request->session()->get('is_admin') ? 204 : 401, [
            'Cache-Control' => 'no-store',
        ]);
    }

    public function loginForm(?string $error = null)
    {
        return view('login', compact('error'));
    }

    public function login(Request $request)
    {
        $login = trim($request->input('login', ''));
        $password = $request->input('password', '');

        $adminLogin = config('app.admin_login', 'admin');
        $adminPasswordHash = config('app.admin_password_hash', '');

        if ($login === $adminLogin && $adminPasswordHash !== '' && password_verify($password, $adminPasswordHash)) {
            $request->session()->regenerate(true);
            $request->session()->put('is_admin', true);

            if ($request->input('continue') === 'phpmyadmin') {
                return redirect('/phpmyadmin/');
            }

            return redirect('/agents');
        }

        return view('login', ['error' => 'Неверный логин или пароль']);
    }

    public function logout()
    {
        session()->forget(['is_admin', AgentOkController::SESSION_KEY]);
        session()->regenerate(true);

        return redirect('/login');
    }
}
