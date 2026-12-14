<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SaveChannelGroupRequest;
use App\Models\ChannelGroup;
use Illuminate\Http\RedirectResponse;

class ChannelGroupController extends Controller
{
    public function store(SaveChannelGroupRequest $request): RedirectResponse
    {
        ChannelGroup::create($request->validated());

        return to_route('misc', ['tab' => 'groups'])->with('group_status', 'Группа добавлена.');
    }

    public function update(SaveChannelGroupRequest $request, ChannelGroup $group): RedirectResponse
    {
        $group->update($request->validated());

        return to_route('misc', ['tab' => 'groups'])->with('group_status', 'Группа сохранена.');
    }

    public function destroy(ChannelGroup $group): RedirectResponse
    {
        $group->delete();

        return to_route('misc', ['tab' => 'groups'])->with('group_status', 'Группа удалена.');
    }
}
