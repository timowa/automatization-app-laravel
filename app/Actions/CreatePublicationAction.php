<?php

namespace App\Actions;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\PublicationTaskDependenceInspector;
use App\Models\Offer;
use App\Models\Publication;
use App\Scenarios\Scenario;
use App\Scenarios\TaskDispatcher;
use App\Services\Vk\Video\PlanVkArchiveVideoDeletion;
use Illuminate\Support\Facades\DB;

class CreatePublicationAction
{
    public function __construct(
        private PublicationTaskDependenceInspector $dependenceInspector,
        private TaskDispatcher $taskDispatcher,
        private PlanVkArchiveVideoDeletion $archiveVideos,
    ) {}

    public function execute(Offer $offer, Scenario $scenario): void
    {
        $publication = $this->create($offer, $scenario);
        $this->taskDispatcher->dispatch($publication->id);
    }

    public function create(Offer $offer, Scenario $scenario, bool $internalOnly = false): Publication
    {
        return DB::transaction(function () use ($offer, $scenario, $internalOnly) {
            $publication = Publication::updateOrCreate(['offer_id' => $offer->id, 'channel' => 'vk'], [
                'offer_id' => $offer->id,
                'scenario' => $scenario->type(),
                'state' => 'tasks',
            ]);

            if ($publication->tasks()->exists()) {
                return $publication;
            }
            $types = array_values(array_filter($scenario->tasks(),
                fn ($type) => ! $internalOnly || $type === PublicationTaskType::VK_END_LOOP_STORY));
            if (! empty($offer->payload['videos']) && ! $offer->images()->exists()) {
                // Видео разрешает начать публикацию, но не заменяет фотографию для баннера или товара.
                $types = array_filter($types, static fn (PublicationTaskType $type): bool => ! in_array($type, [
                    PublicationTaskType::VK_UPLOAD_IMAGES,
                    PublicationTaskType::VK_STORY,
                    PublicationTaskType::VK_LOOP_STORY,
                    PublicationTaskType::VK_CREATE_PRODUCT,
                ], true));
            }
            $actions = [];
            foreach ($types as $type) {
                $parent = $this->dependenceInspector->inspect($type);
                $actions[] = [
                    'id' => $type->value, 'type' => $type,
                    'depends_on' => $parent !== null && in_array($parent, $types, true) ? [$parent->value] : [],
                ];
            }
            $this->createPlan($publication, [...$actions, ...($internalOnly ? [] : $this->archiveVideos->actions($offer))]);

            return $publication;
        });
    }

    public function createPlan(Publication $publication, array $actions): void
    {
        if ($publication->channel === 'vk') {
            $post = collect($actions)->firstWhere('type', PublicationTaskType::VK_POST);
            if ($post !== null) {
                $videoCheck = PublicationTaskType::VK_CHECK_VIDEOS;
                $actions[] = ['id' => $videoCheck->value, 'type' => $videoCheck, 'depends_on' => [$post['id']]];
            }
        }

        // Сохраняем состав плана до создания задач, пока не изменились группы и правила.
        $publication->update(['metadata' => [
            ...($publication->metadata ?? []),
            'expected_actions' => array_values(array_column($actions, 'id')),
        ]]);
        $tasks = [];
        foreach ($actions as $action) {
            $type = $action['type'] ?? ($publication->channel === 'ok' ? match ($action['operation']) {
                'post' => PublicationTaskType::OK_POST,
                'moment' => PublicationTaskType::OK_MOMENT,
                'reshare' => PublicationTaskType::OK_REPOST,
                'product' => PublicationTaskType::OK_PRODUCT,
                'close' => PublicationTaskType::OK_CLOSE_PRODUCT,
            } : PublicationTaskType::CHANNEL_ACTION);
            $tasks[$action['id']] = $publication->tasks()->create([
                'type' => $type, 'status' => PublicationTaskStatus::WAITING,
                'action_key' => $action['id'], 'operation' => $action['operation'] ?? null,
                'destination' => $action['destination'] ?? null,
            ]);
        }
        foreach ($actions as $action) {
            $dependencies = $action['depends_on'] ?? [];
            if (count($dependencies) > 1) {
                throw new \InvalidArgumentException('Only a single task dependency is supported.');
            }
            $parent = $dependencies ? ($tasks[$dependencies[0]] ?? throw new \InvalidArgumentException('Missing dependency.')) : null;
            $tasks[$action['id']]->update([
                'dependent_task_id' => $parent?->id,
                'status' => $parent ? PublicationTaskStatus::WAITING : PublicationTaskStatus::PENDING,
            ]);
        }
    }
}
