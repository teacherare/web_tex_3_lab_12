<?php

namespace App\Http\Controllers;

use App\Services\SystemHealthService;
use Illuminate\Http\Response;

class SystemHealthController extends Controller
{
    public function __construct(private SystemHealthService $health) {}

    public function index(): Response
    {
        return response()->view('admin.system-health.index', ['health' => $this->health->dashboard()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function data(): Response
    {
        return response()->view('admin.system-health.data', ['health' => $this->health->dashboard()])
            ->header('Cache-Control', 'private, no-store');
    }
}
