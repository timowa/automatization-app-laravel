<?php

namespace App\Actions;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\PublicationTaskDependenceInspector;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Scenarios\Scenario;
use App\Scenarios\TaskDispatcher;
use Illuminate\Support\Facades\DB;

class CreatePublicationAction
{
    public function __construct(
        private PublicationTaskDependenceInspector $dependenceInspector,
        private TaskDispatcher $taskDispatcher,
    ) {}

    public function execute(Offer $offer, Scenario $scenario): void
    {
        $publication = $this->create($offer, $scenario);
        $this->taskDispatcher->dispatch($publication->id);
    }

    public function create(Offer $offer, Scenario $scenario, bool $internalOnly = false): Publication
    {
        return DB::transaction(function () use ($offer, $scenario, $internalOnly) {
            $publication = Publication::create([
                'offer_id' => $offer->id,
                'scenario' => $scenario->type(),
            ]);

            $tasks = [];
            foreach ($scenario->tasks() as $type) {
                if ($internalOnly && $type !== PublicationTaskType::VK_END_LOOP_STORY) {
                    continue;
                }

                $dependsOn = $this->dependenceInspector->inspect($type);
                $parentTask = $dependsOn !== null ? ($tasks[$dependsOn->value] ?? null) : null;

                $attributes = [
                    'publication_id' => $publication->id,
                    'type' => $type,
                    'status' => $parentTask !== null
                        ? PublicationTaskStatus::WAITING
                        : PublicationTaskStatus::PENDING,
                ];

                if ($parentTask !== null) {
                    $attributes['dependent_task_id'] = $parentTask->id;
                }

                $tasks[$type->value] = PublicationTask::create($attributes);
            }

            return $publication;
        });
    }
}
