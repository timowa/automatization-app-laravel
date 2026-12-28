<?php

namespace Tests\Unit;

use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Helpers\JobResolver;
use App\Helpers\PublicationTaskDependenceInspector;
use App\Helpers\ScenarioVkPostTemplateResolver;
use App\Jobs;
use App\Scenarios\ScenarioFactory;
use App\Services\Vk\WallPost\Templates;
use Illuminate\Contracts\Queue\ShouldQueue;
use PHPUnit\Framework\TestCase;

class BackendImplementationTest extends TestCase
{
    public function test_scenario_factory_returns_twelve_scenarios_in_order(): void
    {
        $factory = new ScenarioFactory;
        $list = $factory->list();

        $this->assertCount(12, $list);

        $expected = [
            ScenarioType::ANNOUNCEMENT->value,
            ScenarioType::RENT->value,
            ScenarioType::SALE->value,
            ScenarioType::PRICE_CHANGED->value,
            ScenarioType::AGENT_CHANGED->value,
            ScenarioType::BOOKING->value,
            ScenarioType::SOLD->value,
            ScenarioType::RENT_OUT->value,
            ScenarioType::FEEDBACK->value,
            ScenarioType::WITHDRAWN->value,
            ScenarioType::DELAYED->value,
            ScenarioType::DELETED->value,
        ];

        $actual = array_map(fn ($scenario) => (new $scenario)->type()->value, $list);

        $this->assertSame($expected, $actual);
    }

    public function test_job_resolver_returns_class_for_every_task_type(): void
    {
        $resolver = new JobResolver;

        $expected = [
            'vk_upload_images' => Jobs\UploadVkImagesJob::class,
            'vk_post' => Jobs\CreateVkPostJob::class,
            'vk_repost' => Jobs\CreateVkRepostJob::class,
            'vk_story' => Jobs\CreateVkStoriesJob::class,
            'vk_loop_story' => Jobs\CreateVkLoopStoryJob::class,
            'vk_end_loop_story' => Jobs\EndVkLoopStoryJob::class,
            'vk_like' => Jobs\CreateVkLikeJob::class,
            'vk_comment' => Jobs\CreateVkCommentJob::class,
            'vk_create_product' => Jobs\CreateVkProductJob::class,
            'vk_edit_product' => Jobs\EditVkProductJob::class,
            'vk_archive_product' => Jobs\ArchiveVkProductJob::class,
            'vk_delete_archive_video' => Jobs\DeleteVideosFromArchivePost::class,
            'vk_check_videos' => Jobs\CheckPublicationVideosJob::class,
            'vk_upload_video' => Jobs\UploadPublicationVideoJob::class,
            'ok_check_videos' => Jobs\CheckPublicationVideosJob::class,
            'ok_upload_video' => Jobs\UploadPublicationVideoJob::class,
            'ok_post' => Jobs\CreateOkPostJob::class,
            'ok_moment' => Jobs\CreateOkMomentJob::class,
            'ok_repost' => Jobs\CreateOkRepostJob::class,
            'ok_product' => Jobs\PublishOkProductJob::class,
            'ok_close_product' => Jobs\CloseOkProductJob::class,
            'channel_action' => Jobs\ExecuteChannelTaskJob::class,
        ];
        $this->assertCount(count(PublicationTaskType::cases()), $expected);
        foreach (PublicationTaskType::cases() as $type) {
            $class = $resolver->resolve($type);
            $this->assertSame($expected[$type->value], $class);
            $this->assertTrue(is_subclass_of($class, ShouldQueue::class));
        }
    }

    public function test_dependence_inspector_returns_expected_dependencies(): void
    {
        $inspector = new PublicationTaskDependenceInspector;

        $this->assertNull($inspector->inspect(PublicationTaskType::VK_UPLOAD_IMAGES));
        $this->assertNull($inspector->inspect(PublicationTaskType::VK_END_LOOP_STORY));

        $this->assertSame(PublicationTaskType::VK_UPLOAD_IMAGES, $inspector->inspect(PublicationTaskType::VK_POST));

        $this->assertSame(PublicationTaskType::VK_POST, $inspector->inspect(PublicationTaskType::VK_STORY));
        $this->assertSame(PublicationTaskType::VK_POST, $inspector->inspect(PublicationTaskType::VK_LOOP_STORY));
        $this->assertSame(PublicationTaskType::VK_POST, $inspector->inspect(PublicationTaskType::VK_COMMENT));
        $this->assertSame(PublicationTaskType::VK_POST, $inspector->inspect(PublicationTaskType::VK_REPOST));
        $this->assertSame(PublicationTaskType::VK_POST, $inspector->inspect(PublicationTaskType::VK_LIKE));
        $this->assertSame(PublicationTaskType::VK_POST, $inspector->inspect(PublicationTaskType::VK_CREATE_PRODUCT));

        $this->assertSame(PublicationTaskType::VK_CREATE_PRODUCT, $inspector->inspect(PublicationTaskType::VK_EDIT_PRODUCT));
        $this->assertSame(PublicationTaskType::VK_CREATE_PRODUCT, $inspector->inspect(PublicationTaskType::VK_ARCHIVE_PRODUCT));
    }

    public function test_scenario_template_resolver_returns_template_for_post_scenarios(): void
    {
        $resolver = new ScenarioVkPostTemplateResolver;

        $expected = [
            'announcement' => Templates\AnnouncementTemplate::class,
            'rent' => Templates\RentTemplate::class,
            'sale' => Templates\SaleTemplate::class,
            'agent_changed' => Templates\SaleTemplate::class,
            'price_changed' => Templates\PriceChangedTemplate::class,
            'booking' => Templates\BookedTemplate::class,
            'sold' => Templates\SoldTemplate::class,
            'rent_out' => Templates\RentOutTemplate::class,
            'feedback' => Templates\FeedbackTemplate::class,
        ];

        foreach ($expected as $scenario => $class) {
            $this->assertSame($class, $resolver->resolve(ScenarioType::from($scenario))::class);
        }
    }
}
