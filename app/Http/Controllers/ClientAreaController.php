<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClientAreaController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(($request->user()?->role ?? '') === 'client', 403);

        $projects = Project::query()
            ->where('client_id', $request->user()->client_id)
            ->with('grantReference:id,name')
            ->latest('id')
            ->get()
            ->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'status' => $project->status,
                'current_phase' => $project->current_phase,
                'grant_reference_name' => $project->grantReference?->name,
                'start_date' => optional($project->start_date)->format('Y-m-d'),
            ])
            ->values();

        return Inertia::render('ClientArea/Index', [
            'projects' => $projects,
        ]);
    }
}
