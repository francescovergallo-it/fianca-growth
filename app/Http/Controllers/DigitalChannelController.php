<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDigitalChannelRequest;
use App\Models\DigitalChannel;
use App\Models\Project;

class DigitalChannelController extends Controller
{
    public function store(StoreDigitalChannelRequest $request, Project $project)
    {
        $project->digitalChannels()->create($request->validated());

        return redirect()
            ->route('projects.tech-census.index', $project)
            ->with('success', 'Canale digitale salvato.');
    }

    public function update(StoreDigitalChannelRequest $request, Project $project, DigitalChannel $digitalChannel)
    {
        abort_if((int) $digitalChannel->project_id !== (int) $project->id, 404);

        $digitalChannel->update($request->validated());

        return redirect()
            ->route('projects.tech-census.index', $project)
            ->with('success', 'Canale digitale aggiornato.');
    }
}
