<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SaveChannelGroupRequest;
use App\Models\ChannelGroup;
use App\Services\Posting\ChannelGroupDirectory;
use Illuminate\Http\RedirectResponse;

final class ChannelGroupController extends Controller
{
    public function store(SaveChannelGroupRequest $request, ChannelGroupDirectory $groups): RedirectResponse
    {
        $groups->save(new ChannelGroup, $request->validated());

        return $this->backToGroups('Группа добавлена.');
    }

    public function update(SaveChannelGroupRequest $request, ChannelGroup $group, ChannelGroupDirectory $groups): RedirectResponse
    {
        $groups->save($group, $request->validated());

        return $this->backToGroups('Изменения сохранены.');
    }

    public function destroy(ChannelGroup $group, ChannelGroupDirectory $groups): RedirectResponse
    {
        $groups->delete($group);

        return $this->backToGroups('Группа удалена.');
    }

    private function backToGroups(string $message): RedirectResponse
    {
        return redirect()->route('settings.section', ['section' => 'groups'])->with('group_status', $message);
    }
}
