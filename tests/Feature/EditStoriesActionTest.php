<?php

namespace Tests\Feature;

use App\Enums\StoryStatus;
use App\Enums\StoryType;
use App\Enums\UserRole;
use App\Models\Story;
use App\Models\Tag;
use App\Models\User;
use App\Nova\Actions\EditStories;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Nova\Http\Requests\NovaRequest;
use Tests\TestCase;
use Wm\WmPackage\Nova\Fields\Choice\Choice;

/**
 * I tag scelti nell'action «Modifica» si aggiungono a quelli presenti (oc:9247).
 *
 * I test passano dall'endpoint di Nova e non da handle(): Choice invia i valori
 * come testo ("12,15"), ed è quella la forma da dimostrare.
 */
class EditStoriesActionTest extends TestCase
{
    use DatabaseTransactions;

    private User $developer;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        $this->developer = User::factory()->create(['roles' => [UserRole::Developer]]);
    }

    private function makeStory(array $tagIds = []): Story
    {
        $story = Story::factory()->create([
            'status' => StoryStatus::New->value,
            'type' => StoryType::Feature->value,
            'user_id' => null,
            'tester_id' => null,
            'epic_id' => null,
        ]);
        $story->tags()->syncWithoutDetaching($tagIds);

        return $story;
    }

    private function tagIds(Story $story): array
    {
        return $story->tags()->pluck('tags.id')->sort()->values()->all();
    }

    private function runAction(array $stories, array $fields): void
    {
        $uriKey = (new EditStories)->uriKey();

        $this->actingAs($this->developer)
            ->postJson("/nova-api/stories/action?action={$uriKey}", array_merge([
                'resources' => array_map(fn (Story $story) => $story->id, $stories),
            ], $fields))
            ->assertOk();
    }

    public function test_selected_tags_are_added_and_existing_ones_are_kept(): void
    {
        [$first, $second, $existing] = Tag::factory()->count(3)->create()->all();
        $stories = [
            $this->makeStory([$existing->id]),
            $this->makeStory([$existing->id, $first->id]),
            $this->makeStory([$first->id, $second->id]),
        ];
        $before = array_map(fn (Story $story) => $this->tagIds($story), $stories);

        $this->runAction($stories, ['tags' => "{$first->id},{$second->id}"]);

        foreach ($stories as $index => $story) {
            $expected = collect($before[$index])
                ->merge([$first->id, $second->id])->unique()->sort()->values()->all();
            // Il confronto sull'elenco intero esclude anche i duplicati sul pivot.
            $this->assertSame($expected, $this->tagIds($story));
        }
    }

    public function test_without_tags_only_the_other_fields_change(): void
    {
        $story = $this->makeStory([Tag::factory()->create()->id]);
        $before = $this->tagIds($story);

        $this->runAction([$story], ['tags' => '', 'type' => StoryType::Bug->value]);

        $this->assertSame($before, $this->tagIds($story));
        $this->assertSame(StoryType::Bug->value, $story->fresh()->type);
    }

    public function test_tags_field_is_a_multiple_choice_with_string_values(): void
    {
        $tag = Tag::factory()->create();

        $field = collect((new EditStories)->fields(NovaRequest::create('/')))
            ->first(fn ($field) => $field->attribute === 'tags');

        $this->assertInstanceOf(Choice::class, $field);
        $this->assertTrue($field->meta['multiple']);
        $this->assertSame(__('Search tags...'), $field->meta['searchPlaceholder']);
        $this->assertContains(
            ['value' => (string) $tag->id, 'label' => $tag->name],
            $field->meta['options']
        );
    }

    public function test_search_placeholder_is_translated(): void
    {
        $this->assertSame('Cerca un tag...', __('Search tags...', [], 'it'));
        $this->assertSame('Search tags...', __('Search tags...', [], 'en'));
    }
}
