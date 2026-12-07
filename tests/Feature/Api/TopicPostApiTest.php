<?php

namespace Tests\Feature\Api;

use App\Models\Mahala;
use App\Models\PushToken;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\File;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TopicPostApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_and_lists_topics(): void
    {
        $user = User::factory()->create();
        $mahala = $this->createMahala();

        $response = $this->postJson('/api/topics', [
            'mahala_id' => $mahala->id,
            'created_by_user_id' => $user->id,
            'name' => 'Servisne dojave',
            'description' => 'Kvarovi, radovi i korisne servisne informacije',
            'icon' => 'construct',
            'is_premium' => true,
            'is_system' => false,
            'status' => 1,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.mahala_id', $mahala->id)
            ->assertJsonPath('data.created_by_user_id', $user->id)
            ->assertJsonPath('data.name', 'Servisne dojave')
            ->assertJsonPath('data.slug', 'servisne-dojave')
            ->assertJsonPath('data.icon', 'construct')
            ->assertJsonPath('data.is_premium', true)
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.status', 1);

        $this->assertDatabaseHas('topics', [
            'id' => $response->json('data.id'),
            'mahala_id' => $mahala->id,
            'slug' => 'servisne-dojave',
        ]);

        $this->getJson('/api/topics')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $response->json('data.id'));
    }

    public function test_it_creates_and_lists_posts(): void
    {
        $user = User::factory()->create();
        $mahala = $this->createMahala();
        $topic = Topic::query()->create([
            'mahala_id' => $mahala->id,
            'created_by_user_id' => $user->id,
            'name' => 'Glavna',
            'slug' => 'glavna',
            'description' => 'Glavni lokalni tok za sve oko tebe',
            'is_premium' => false,
            'is_system' => true,
            'status' => 1,
        ]);

        $response = $this->postJson('/api/posts', [
            'topic_id' => 'glavna',
            'author_user_id' => $user->id,
            'mahala_id' => $mahala->id,
            'content' => 'Ima li ko za kafu?',
            'image_uri' => null,
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.topic_id', 'glavna')
            ->assertJsonPath('data.author_user_id', $user->id)
            ->assertJsonPath('data.author_username', $user->username)
            ->assertJsonPath('data.mahala_id', $mahala->id)
            ->assertJsonPath('data.content', 'Ima li ko za kafu?')
            ->assertJsonPath('data.color_hex', '#f59e0b')
            ->assertJsonPath('data.is_anonymous', true)
            ->assertJsonPath('data.status', 1)
            ->assertJsonPath('data.hidden', false);

        $this->assertDatabaseHas('posts', [
            'id' => $response->json('data.id'),
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
        ]);

        $this->getJson('/api/posts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $response->json('data.id'));
    }

    public function test_it_uploads_and_compresses_post_image_to_public_uploads(): void
    {
        $mahala = $this->createMahala();

        $response = $this->post('/api/posts', [
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Post sa slikom',
            'image' => UploadedFile::fake()->image('post.png', 1600, 1200),
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ], [
            'Accept' => 'application/json',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.content', 'Post sa slikom');

        $imageUri = $response->json('data.image_uri');
        $this->assertIsString($imageUri);
        $this->assertStringStartsWith('/uploads/posts/', $imageUri);

        $path = parse_url($imageUri, PHP_URL_PATH);
        $absolutePath = public_path(ltrim($path, '/'));
        $this->assertFileExists($absolutePath);
        $this->assertLessThanOrEqual(100 * 1024, File::size($absolutePath));

        File::delete($absolutePath);
    }

    public function test_ai_moderation_can_reject_a_post_and_delete_uploaded_image(): void
    {
        config([
            'services.post_ai_moderation.enabled' => true,
            'services.openrouter.api_key' => 'test-key',
        ]);

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'allowed' => false,
                                'reason' => 'Objava nije prosla sigurnosnu provjeru.',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $mahala = $this->createMahala();
        $beforeUploadCount = count(File::glob(public_path('uploads/posts/*/*/*.jpg')) ?: []);

        $response = $this->post('/api/posts', [
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Zabranjen sadrzaj',
            'image' => UploadedFile::fake()->image('post.png', 900, 700),
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ], [
            'Accept' => 'application/json',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->assertDatabaseMissing('posts', [
            'content' => 'Zabranjen sadrzaj',
        ]);

        $this->assertCount($beforeUploadCount, File::glob(public_path('uploads/posts/*/*/*.jpg')) ?: []);
    }

    public function test_ai_moderation_can_reject_a_topic(): void
    {
        config([
            'services.post_ai_moderation.enabled' => true,
            'services.openrouter.api_key' => 'test-key',
        ]);

        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'allowed' => false,
                                'reason' => 'Tema nije prosla sigurnosnu provjeru.',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $mahala = $this->createMahala();

        $response = $this->postJson('/api/topics', [
            'mahala_id' => $mahala->id,
            'name' => 'Zabranjena tema',
            'description' => 'Opis zabranjene teme.',
            'status' => 1,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertDatabaseMissing('topics', [
            'mahala_id' => $mahala->id,
            'name' => 'Zabranjena tema',
        ]);
    }

    public function test_it_creates_and_lists_comments_for_a_post(): void
    {
        $user = User::factory()->create();
        $mahala = $this->createMahala();
        Sanctum::actingAs($user);
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $user->id,
            'mahala_id' => $mahala->id,
            'content' => 'Post sa komentarima',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $response = $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $user->id,
            'content' => 'Prvi komentar',
            'is_anonymous' => true,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.post_id', $post->id)
            ->assertJsonPath('data.parent_id', null)
            ->assertJsonPath('data.author_user_id', $user->id)
            ->assertJsonPath('data.author_username', $user->username)
            ->assertJsonPath('data.content', 'Prvi komentar')
            ->assertJsonPath('data.is_anonymous', true)
            ->assertJsonPath('data.status', 1);

        $this->assertDatabaseHas('comments', [
            'id' => $response->json('data.id'),
            'post_id' => $post->id,
            'author' => $user->id,
            'content' => 'Prvi komentar',
            'status' => 1,
        ]);

        $this->getJson("/api/posts/{$post->id}/comments")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $response->json('data.id'));

        $this->getJson("/api/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.comments_count', 1)
            ->assertJsonPath('data.comments.0.author_user_id', $user->id)
            ->assertJsonPath('data.comments.0.author_username', $user->username)
            ->assertJsonPath('data.comments.0.content', 'Prvi komentar');

        $childResponse = $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $user->id,
            'parent_id' => $response->json('data.id'),
            'content' => 'Komentar na komentar',
            'is_anonymous' => false,
        ]);

        $childResponse
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $response->json('data.id'))
            ->assertJsonPath('data.content', 'Komentar na komentar');

        $nestedChildResponse = $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $user->id,
            'parent_id' => $childResponse->json('data.id'),
            'content' => 'Odgovor na odgovor',
            'is_anonymous' => true,
        ]);

        $nestedChildResponse
            ->assertCreated()
            ->assertJsonPath('data.parent_id', $childResponse->json('data.id'))
            ->assertJsonPath('data.content', 'Odgovor na odgovor');
    }

    public function test_authenticated_user_can_vote_on_a_post(): void
    {
        $user = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'content' => 'Post za glasanje',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/posts/{$post->id}/vote", ['value' => 1])
            ->assertOk()
            ->assertJsonPath('data.post_id', $post->id)
            ->assertJsonPath('data.upvotes', 1)
            ->assertJsonPath('data.downvotes', 0)
            ->assertJsonPath('data.my_vote', 1);

        $this->postJson("/api/posts/{$post->id}/vote", ['value' => -1])
            ->assertOk()
            ->assertJsonPath('data.upvotes', 0)
            ->assertJsonPath('data.downvotes', 1)
            ->assertJsonPath('data.my_vote', -1);

        $this->assertDatabaseCount('post_votes', 1);

        $this->postJson("/api/posts/{$post->id}/vote", ['value' => 0])
            ->assertOk()
            ->assertJsonPath('data.upvotes', 0)
            ->assertJsonPath('data.downvotes', 0)
            ->assertJsonPath('data.my_vote', 0);

        $this->assertDatabaseCount('post_votes', 0);
    }

    public function test_authenticated_user_can_record_one_post_view(): void
    {
        $user = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'content' => 'Post sa slikom za pregled',
            'image_uri' => '/uploads/posts/test.jpg',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/posts/{$post->id}/view")
            ->assertOk()
            ->assertJsonPath('data.post_id', $post->id)
            ->assertJsonPath('data.views_count', 1);

        $this->postJson("/api/posts/{$post->id}/view")
            ->assertOk()
            ->assertJsonPath('data.views_count', 1);

        $this->assertDatabaseCount('post_views', 1);

        $this->getJson("/api/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.views_count', 1);
    }

    public function test_authenticated_user_can_vote_on_a_comment(): void
    {
        $user = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'content' => 'Post sa komentarom za glasanje',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);
        $comment = \App\Models\Comment::query()->create([
            'post_id' => $post->id,
            'author' => $user->id,
            'content' => 'Komentar za glasanje',
            'is_anonymous' => true,
            'status' => 1,
        ]);

        Sanctum::actingAs($user);

        $this->postJson("/api/comments/{$comment->id}/vote", ['value' => 1])
            ->assertOk()
            ->assertJsonPath('data.reply_id', $comment->id)
            ->assertJsonPath('data.upvotes', 1)
            ->assertJsonPath('data.downvotes', 0)
            ->assertJsonPath('data.my_vote', 1);

        $this->getJson("/api/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.comments.0.upvotes', 1)
            ->assertJsonPath('data.comments.0.downvotes', 0)
            ->assertJsonPath('data.comments.0.my_vote', 1);
    }

    public function test_authenticated_user_can_read_and_update_settings(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->getJson('/api/user-settings')
            ->assertOk()
            ->assertJsonPath('data.notifications_app', true)
            ->assertJsonPath('data.notifications', true)
            ->assertJsonPath('data.notifications_app_location', true)
            ->assertJsonPath('data.notifications_app_comments', true)
            ->assertJsonPath('data.notifications_app_votes', true)
            ->assertJsonPath('data.notifications_location', true)
            ->assertJsonPath('data.notifications_startup_mahalas', true)
            ->assertJsonPath('data.notifications_comments', true)
            ->assertJsonPath('data.notifications_votes', true)
            ->assertJsonPath('data.locale', 'bs')
            ->assertJsonPath('data.pro_status', 0);

        $this->patchJson('/api/user-settings', [
            'notifications_app' => false,
            'notifications' => false,
            'notifications_comments' => false,
            'notifications_votes' => false,
            'notifications_location' => false,
            'notifications_startup_mahalas' => false,
            'locale' => 'bs',
            'pro_status' => 1,
            'pro_started_at' => now()->subDay()->toDateTimeString(),
            'pro_ends_at' => now()->addMonth()->toDateTimeString(),
        ])
            ->assertOk()
            ->assertJsonPath('data.notifications_app', true)
            ->assertJsonPath('data.notifications', true)
            ->assertJsonPath('data.notifications_app_comments', false)
            ->assertJsonPath('data.notifications_app_votes', false)
            ->assertJsonPath('data.notifications_location', false)
            ->assertJsonPath('data.notifications_startup_mahalas', false)
            ->assertJsonPath('data.pro_status', 1);

        $this->assertDatabaseHas('user_settings', [
            'user_id' => $user->id,
            'notifications_comments' => false,
            'notifications_votes' => false,
            'notifications_location' => false,
            'notifications_startup_mahalas' => false,
            'locale' => 'bs',
            'pro_status' => 1,
        ]);
    }

    public function test_authenticated_user_can_register_expo_push_token(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $this->postJson('/api/push-tokens', [
            'token' => 'ExponentPushToken[test-token]',
            'provider' => 'expo',
            'platform' => 'android',
            'notification_channel_id' => 'mahala-notifications',
            'sound' => 'new-notification.mp3',
            'preferences' => [
                'app' => true,
                'comments' => true,
                'votes' => false,
                'location' => true,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.provider', 'expo')
            ->assertJsonPath('data.platform', 'android');

        $this->assertDatabaseHas('push_tokens', [
            'user_id' => $user->id,
            'token' => 'ExponentPushToken[test-token]',
            'provider' => 'expo',
            'platform' => 'android',
            'notification_channel_id' => 'mahala-notifications',
            'sound' => 'new-notification.mp3',
            'disabled_at' => null,
        ]);
    }

    public function test_authenticated_user_can_sync_revenuecat_pro_entitlement(): void
    {
        config([
            'services.revenuecat.secret_api_key' => 'rc_secret_test',
            'services.revenuecat.pro_entitlement_id' => 'pro',
        ]);

        $user = User::factory()->create();

        Http::fake([
            "https://api.revenuecat.com/v1/subscribers/mahala-user-{$user->id}" => Http::response([
                'subscriber' => [
                    'entitlements' => [
                        'pro' => [
                            'product_identifier' => 'mahala_pro_yearly',
                            'purchase_date' => now()->subDay()->toIso8601String(),
                            'expires_date' => now()->addYear()->toIso8601String(),
                        ],
                    ],
                ],
            ]),
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/revenuecat/sync-pro')
            ->assertOk()
            ->assertJsonPath('data.app_user_id', "mahala-user-{$user->id}")
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.settings.pro_status', 2);

        $this->assertDatabaseHas('user_settings', [
            'user_id' => $user->id,
            'pro_status' => 0,
            'revenuecat_pro_status' => 2,
        ]);

        $this->getJson('/api/user-settings')->assertJsonPath('data.pro_status', 2);
    }

    public function test_revenuecat_sync_uses_first_active_entitlement_as_pro_fallback(): void
    {
        config([
            'services.revenuecat.secret_api_key' => 'rc_secret_test',
            'services.revenuecat.pro_entitlement_id' => 'pro',
        ]);

        $user = User::factory()->create();

        Http::fake([
            "https://api.revenuecat.com/v1/subscribers/mahala-user-{$user->id}" => Http::response([
                'subscriber' => [
                    'entitlements' => [
                        'mahala_pro' => [
                            'product_identifier' => 'monthly',
                            'purchase_date' => now()->subDay()->toIso8601String(),
                            'expires_date' => now()->addMinutes(5)->toIso8601String(),
                        ],
                    ],
                ],
            ]),
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/revenuecat/sync-pro')
            ->assertOk()
            ->assertJsonPath('data.entitlement_id', 'mahala_pro')
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.settings.pro_status', 1);
    }

    public function test_revenuecat_sync_preserves_backend_pro_and_either_active_period_grants_access(): void
    {
        $this->freezeTime();
        config(['services.revenuecat.secret_api_key' => 'rc_secret_test']);
        $user = User::factory()->create();
        $settings = $user->settings()->create(['pro_status' => 1]);
        Sanctum::actingAs($user);

        Http::fake([
            "https://api.revenuecat.com/v1/subscribers/mahala-user-{$user->id}" => Http::sequence()
                ->push(['subscriber' => ['entitlements' => []]])
                ->push(['subscriber' => ['entitlements' => ['pro' => [
                    'product_identifier' => 'mahala_pro_yearly',
                    'purchase_date' => now()->subDay()->toIso8601String(),
                    'expires_date' => now()->addDays(3)->toIso8601String(),
                ]]]])
                ->push(['subscriber' => ['entitlements' => []]]),
        ]);

        $this->postJson('/api/revenuecat/sync-pro')->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.settings.pro_status', 1)
            ->assertJsonPath('data.settings.pro_ends_at', null);

        $settings->update(['pro_ends_at' => now()->addDay()]);
        $this->postJson('/api/revenuecat/sync-pro')->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.settings.pro_status', 2);
        $this->assertDatabaseHas('user_settings', [
            'user_id' => $user->id,
            'pro_status' => 1,
            'pro_ends_at' => now()->addDay()->toDateTimeString(),
            'revenuecat_pro_status' => 2,
        ]);

        $this->travel(2)->days();
        $this->getJson('/api/user-settings')->assertJsonPath('data.pro_status', 2);

        $this->travel(1)->days();
        $this->getJson('/api/user-settings')->assertJsonPath('data.pro_status', 0);

        $settings->update(['pro_started_at' => now()->addDay(), 'pro_ends_at' => now()->addDays(2)]);
        $this->postJson('/api/revenuecat/sync-pro')->assertOk()
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.settings.pro_status', 0);
        $this->travel(1)->days();
        $this->getJson('/api/user-settings')->assertJsonPath('data.pro_status', 1);
    }

    public function test_authenticated_user_can_change_password(): void
    {
        $user = User::factory()->create([
            'password' => 'old-password',
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/auth/change-password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertUnprocessable();

        $this->postJson('/api/auth/change-password', [
            'current_password' => 'old-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check(
            'new-password',
            $user->fresh()->password,
        ));
    }

    public function test_authenticated_user_can_update_username_and_name_but_not_email(): void
    {
        $user = User::factory()->create([
            'username' => 'old_username',
            'name' => 'Old Name',
            'email' => 'old@example.com',
        ]);

        Sanctum::actingAs($user);

        $this->patchJson('/api/auth/profile', [
            'username' => 'new_username',
            'name' => 'New Name',
            'email' => 'new@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('user.username', 'new_username')
            ->assertJsonPath('user.name', 'New Name')
            ->assertJsonPath('user.email', 'old@example.com');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'username' => 'new_username',
            'name' => 'New Name',
            'email' => 'old@example.com',
        ]);
    }

    public function test_commenting_on_someones_post_creates_notification(): void
    {
        $owner = User::factory()->create();
        $commenter = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava za komentar',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $commenter->id,
            'content' => 'Novi komentar',
            'is_anonymous' => false,
        ])->assertCreated();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'from_user_id' => $commenter->id,
            'type' => 1,
            'related_post_id' => $post->id,
        ]);
    }

    public function test_commenting_on_someones_post_sends_expo_push_to_registered_tokens(): void
    {
        Http::fake([
            'https://exp.host/--/api/v2/push/send' => Http::response([
                'data' => [
                    ['status' => 'ok', 'id' => 'expo-ticket-id'],
                ],
            ]),
        ]);

        $owner = User::factory()->create();
        $commenter = User::factory()->create(['username' => 'komentator']);
        PushToken::query()->create([
            'user_id' => $owner->id,
            'token' => 'ExponentPushToken[owner-token]',
            'provider' => 'expo',
            'platform' => 'android',
            'notification_channel_id' => 'mahala-notifications',
            'sound' => 'new-notification.mp3',
            'preferences' => [
                'app' => true,
                'comments' => true,
                'votes' => true,
            ],
        ]);
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava za push',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        Sanctum::actingAs($commenter);

        $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $commenter->id,
            'content' => 'Novi push komentar',
            'is_anonymous' => false,
        ])->assertCreated();

        Http::assertSent(function ($request) {
            $payload = $request->data()[0] ?? [];

            return $request->url() === 'https://exp.host/--/api/v2/push/send'
                && $payload['to'] === 'ExponentPushToken[owner-token]'
                && $payload['title'] === 'Novi komentar'
                && $payload['channelId'] === 'mahala-notifications'
                && $payload['sound'] === 'new_notification.mp3'
                && $payload['data']['type'] === 'notification';
        });
    }

    public function test_replying_to_someones_comment_creates_comment_reply_notification_and_push(): void
    {
        Http::fake([
            'https://exp.host/--/api/v2/push/send' => Http::response([
                'data' => [
                    ['status' => 'ok', 'id' => 'expo-ticket-id'],
                ],
            ]),
        ]);

        $postOwner = User::factory()->create();
        $commentOwner = User::factory()->create();
        $replier = User::factory()->create(['username' => 'odgovor']);
        PushToken::query()->create([
            'user_id' => $commentOwner->id,
            'token' => 'ExponentPushToken[parent-comment-owner]',
            'provider' => 'expo',
            'platform' => 'android',
            'notification_channel_id' => 'mahala-notifications',
            'sound' => 'new-notification.mp3',
            'preferences' => [
                'app' => true,
                'comments' => true,
                'votes' => false,
            ],
        ]);
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $postOwner->id,
            'content' => 'Objava za reply',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);
        $parentComment = \App\Models\Comment::query()->create([
            'post_id' => $post->id,
            'author' => $commentOwner->id,
            'content' => 'Moj komentar',
            'is_anonymous' => false,
            'status' => 1,
        ]);

        $response = $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $replier->id,
            'parent_id' => $parentComment->id,
            'content' => 'Odgovor na komentar',
            'is_anonymous' => false,
        ])->assertCreated();

        $replyId = $response->json('data.id');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $commentOwner->id,
            'from_user_id' => $replier->id,
            'type' => 4,
            'title' => 'comment_reply',
            'body' => 'comment_reply',
            'related_post_id' => $post->id,
            'related_comment_id' => $replyId,
        ]);

        Http::assertSent(function ($request) use ($replyId, $post) {
            $payload = $request->data()[0] ?? [];

            return $request->url() === 'https://exp.host/--/api/v2/push/send'
                && $payload['to'] === 'ExponentPushToken[parent-comment-owner]'
                && $payload['title'] === 'Novi odgovor'
                && $payload['body'] === '@odgovor je odgovorio/la na tvoj komentar.'
                && $payload['data']['notificationType'] === 4
                && $payload['data']['relatedPostId'] === $post->id
                && $payload['data']['relatedCommentId'] === $replyId;
        });
    }

    public function test_reply_to_post_authors_own_comment_creates_only_comment_reply_notification(): void
    {
        $owner = User::factory()->create();
        $replier = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava vlasnika',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);
        $parentComment = \App\Models\Comment::query()->create([
            'post_id' => $post->id,
            'author' => $owner->id,
            'content' => 'Komentar vlasnika',
            'is_anonymous' => false,
            'status' => 1,
        ]);

        $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $replier->id,
            'parent_id' => $parentComment->id,
            'content' => 'Odgovor vlasniku',
            'is_anonymous' => false,
        ])->assertCreated();

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'from_user_id' => $replier->id,
            'type' => 4,
            'related_post_id' => $post->id,
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $owner->id,
            'from_user_id' => $replier->id,
            'type' => 1,
            'related_post_id' => $post->id,
        ]);
    }

    public function test_comment_notifications_can_be_disabled_by_type(): void
    {
        $owner = User::factory()->create();
        $commenter = User::factory()->create();
        $owner->settings()->create([
            'notifications_comments' => false,
        ]);
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava bez comment notifikacije',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $this->postJson("/api/posts/{$post->id}/comments", [
            'author_user_id' => $commenter->id,
            'content' => 'Novi komentar',
            'is_anonymous' => false,
        ])->assertCreated();

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $owner->id,
            'from_user_id' => $commenter->id,
            'type' => 1,
            'related_post_id' => $post->id,
        ]);
    }

    public function test_voting_on_someones_post_creates_notification_when_app_notifications_are_enabled(): void
    {
        $owner = User::factory()->create();
        $voter = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava za glas',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        Sanctum::actingAs($voter);

        $this->postJson("/api/posts/{$post->id}/vote", ['value' => -1])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $owner->id,
            'from_user_id' => $voter->id,
            'type' => 2,
            'vote_value' => -1,
            'related_post_id' => $post->id,
        ]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.type', 2)
            ->assertJsonPath('data.0.from_username', $voter->username)
            ->assertJsonPath('data.0.vote_value', -1)
            ->assertJsonPath('data.0.related_post_id', $post->id);
    }

    public function test_post_and_comment_vote_push_notifications_name_the_voter_in_both_directions(): void
    {
        Http::fake([
            'https://exp.host/--/api/v2/push/send' => Http::response([
                'data' => [['status' => 'ok', 'id' => 'expo-ticket-id']],
            ]),
        ]);

        $owner = User::factory()->create();
        $voter = User::factory()->create(['username' => 'glasac']);
        PushToken::query()->create([
            'user_id' => $owner->id,
            'token' => 'ExponentPushToken[owner-token]',
            'provider' => 'expo',
            'platform' => 'android',
        ]);
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava za glas',
            'status' => 1,
        ]);
        $comment = \App\Models\Comment::query()->create([
            'post_id' => $post->id,
            'author' => $owner->id,
            'content' => 'Komentar za glas',
            'is_anonymous' => true,
            'status' => 1,
        ]);

        Sanctum::actingAs($voter);
        foreach ([1, -1] as $value) {
            $this->postJson("/api/posts/{$post->id}/vote", ['value' => $value])->assertOk();
            $this->postJson("/api/comments/{$comment->id}/vote", ['value' => $value])->assertOk();
        }

        $this->assertSame([
            '@glasac je upvoteao/la tvoju objavu.',
            '@glasac je upvoteao/la tvoj komentar.',
            '@glasac je downvoteao/la tvoju objavu.',
            '@glasac je downvoteao/la tvoj komentar.',
        ], Http::recorded()->map(fn ($exchange) => $exchange[0]->data()[0]['body'])->all());

        Sanctum::actingAs($owner);
        $notifications = $this->getJson('/api/notifications')->assertOk()->collect('data');
        $this->assertSame(array_fill(0, 4, 'glasac'), $notifications->pluck('from_username')->all());
    }

    public function test_vote_notifications_can_be_disabled_by_type(): void
    {
        $owner = User::factory()->create();
        $voter = User::factory()->create();
        $owner->settings()->create([
            'notifications_votes' => false,
        ]);
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava bez vote notifikacije',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        Sanctum::actingAs($voter);

        $this->postJson("/api/posts/{$post->id}/vote", ['value' => 1])
            ->assertOk();

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $owner->id,
            'from_user_id' => $voter->id,
            'type' => 2,
            'related_post_id' => $post->id,
        ]);
    }

    public function test_authenticated_user_can_bulk_see_notifications(): void
    {
        $owner = User::factory()->create();
        $actor = User::factory()->create();
        $otherUser = User::factory()->create();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'author_user_id' => $owner->id,
            'content' => 'Objava za notifikacije',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $firstNotification = \App\Models\Notification::query()->create([
            'user_id' => $owner->id,
            'from_user_id' => $actor->id,
            'type' => 1,
            'title' => 'comment',
            'body' => 'post_comment',
            'related_post_id' => $post->id,
        ]);
        $secondNotification = \App\Models\Notification::query()->create([
            'user_id' => $owner->id,
            'from_user_id' => $actor->id,
            'type' => 2,
            'vote_value' => 1,
            'title' => 'vote',
            'body' => 'post_vote',
            'related_post_id' => $post->id,
        ]);
        $otherNotification = \App\Models\Notification::query()->create([
            'user_id' => $otherUser->id,
            'from_user_id' => $actor->id,
            'type' => 2,
            'vote_value' => -1,
            'title' => 'vote',
            'body' => 'post_vote',
            'related_post_id' => $post->id,
        ]);

        Sanctum::actingAs($owner);

        $this->postJson('/api/notifications/bulk-see', [
            'ids' => [$firstNotification->id, $otherNotification->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.seen_count', 1);

        $this->assertNotNull($firstNotification->fresh()->read_at);
        $this->assertNull($secondNotification->fresh()->read_at);
        $this->assertNull($otherNotification->fresh()->read_at);

        $this->postJson('/api/notifications/bulk-see')
            ->assertOk()
            ->assertJsonPath('data.seen_count', 1);

        $this->assertNotNull($secondNotification->fresh()->read_at);
        $this->assertNull($otherNotification->fresh()->read_at);
    }

    public function test_it_lists_feed_posts_for_current_mahalas(): void
    {
        $firstMahala = $this->createMahala();
        $secondMahala = Mahala::query()->create([
            'id' => 'user-second-mahala',
            'name' => 'Second Mahala',
            'slug' => 'second-mahala',
            'status' => 'published',
            'privacy' => 0,
            'level' => 2,
            'latitude' => 43.86,
            'longitude' => 18.43,
            'coordinates' => [
                ['latitude' => 43.86, 'longitude' => 18.43],
                ['latitude' => 43.87, 'longitude' => 18.44],
                ['latitude' => 43.85, 'longitude' => 18.45],
            ],
            'holes' => [],
        ]);
        $outsideMahala = Mahala::query()->create([
            'id' => 'user-outside-mahala',
            'name' => 'Outside Mahala',
            'slug' => 'outside-mahala',
            'status' => 'published',
            'privacy' => 0,
            'level' => 2,
            'latitude' => 43.80,
            'longitude' => 18.40,
            'coordinates' => [
                ['latitude' => 43.80, 'longitude' => 18.40],
                ['latitude' => 43.81, 'longitude' => 18.41],
                ['latitude' => 43.79, 'longitude' => 18.42],
            ],
            'holes' => [],
        ]);

        $firstPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $firstMahala->id,
            'content' => 'First feed post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);
        \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $secondMahala->id,
            'content' => 'Second feed post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);
        \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $outsideMahala->id,
            'content' => 'Outside feed post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $this->getJson("/api/feed?mahala_ids={$firstMahala->id},{$secondMahala->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $firstPost->id]);
    }

    public function test_it_paginates_feed_posts_for_current_mahalas(): void
    {
        $mahala = $this->createMahala();

        foreach (range(1, 12) as $index) {
            \App\Models\Post::query()->create([
                'topic_id' => 'glavna',
                'mahala_id' => $mahala->id,
                'content' => "Feed post {$index}",
                'is_anonymous' => true,
                'status' => 1,
                'hidden' => false,
            ]);
        }

        $this->getJson("/api/feed?mahala_ids={$mahala->id}&page=1&limit=10")
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.limit', 10)
            ->assertJsonPath('meta.total', 12)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.has_more', true);

        $this->getJson("/api/feed?mahala_ids={$mahala->id}&page=2&limit=10")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.has_more', false);
    }

    public function test_it_sorts_feed_posts_by_thirty_day_upvotes(): void
    {
        $mahala = $this->createMahala();
        $users = User::factory()->count(6)->create();

        $popularPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Popular recent post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
        $lessPopularPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Less popular recent post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $oldPopularPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Old popular post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($users->take(2) as $user) {
            \App\Models\PostVote::query()->forceCreate([
                'post_id' => $popularPost->id,
                'user_id' => $user->id,
                'value' => 1,
                'created_at' => now()->subDays(2),
                'updated_at' => now()->subDays(2),
            ]);
        }

        \App\Models\PostVote::query()->forceCreate([
            'post_id' => $lessPopularPost->id,
            'user_id' => $users[2]->id,
            'value' => 1,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        foreach ($users->slice(3) as $user) {
            \App\Models\PostVote::query()->forceCreate([
                'post_id' => $oldPopularPost->id,
                'user_id' => $user->id,
                'value' => 1,
                'created_at' => now()->subDays(12),
                'updated_at' => now()->subDays(12),
            ]);
        }

        $this->getJson("/api/feed?mahala_ids={$mahala->id}&sort=popular")
            ->assertOk()
            ->assertJsonPath('data.0.id', $oldPopularPost->id);
    }

    public function test_popular_feed_breaks_recent_upvote_ties_by_total_upvotes(): void
    {
        $mahala = $this->createMahala();
        $users = User::factory()->count(5)->create();

        $newerPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Newer one upvote post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $higherTotalPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Higher total upvote post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        \App\Models\PostVote::query()->forceCreate([
            'post_id' => $newerPost->id,
            'user_id' => $users[0]->id,
            'value' => 1,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        \App\Models\PostVote::query()->forceCreate([
            'post_id' => $higherTotalPost->id,
            'user_id' => $users[1]->id,
            'value' => 1,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        foreach ($users->slice(2) as $user) {
            \App\Models\PostVote::query()->forceCreate([
                'post_id' => $higherTotalPost->id,
                'user_id' => $user->id,
                'value' => 1,
                'created_at' => now()->subDays(31),
                'updated_at' => now()->subDays(31),
            ]);
        }

        $this->getJson("/api/feed?mahala_ids={$mahala->id}&sort=popular")
            ->assertOk()
            ->assertJsonPath('data.0.id', $higherTotalPost->id);
    }

    public function test_it_sorts_feed_posts_by_thirty_day_comment_count(): void
    {
        $mahala = $this->createMahala();

        $mostCommentedPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Most commented recent post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
        $lessCommentedPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Less commented recent post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $oldCommentedPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Old commented post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (range(1, 2) as $index) {
            \App\Models\Comment::query()->forceCreate([
                'post_id' => $mostCommentedPost->id,
                'content' => "Recent comment {$index}",
                'is_anonymous' => true,
                'status' => 1,
                'created_at' => now()->subDays(2),
                'updated_at' => now()->subDays(2),
            ]);
        }

        \App\Models\Comment::query()->forceCreate([
            'post_id' => $lessCommentedPost->id,
            'content' => 'Single recent comment',
            'is_anonymous' => true,
            'status' => 1,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        foreach (range(1, 3) as $index) {
            \App\Models\Comment::query()->forceCreate([
                'post_id' => $oldCommentedPost->id,
                'content' => "Old comment {$index}",
                'is_anonymous' => true,
                'status' => 1,
                'created_at' => now()->subDays(12),
                'updated_at' => now()->subDays(12),
            ]);
        }

        $this->getJson("/api/feed?mahala_ids={$mahala->id}&sort=commented")
            ->assertOk()
            ->assertJsonPath('data.0.id', $oldCommentedPost->id);
    }

    public function test_feed_returns_comments_newest_first(): void
    {
        $mahala = $this->createMahala();
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Post with ordered comments',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        \App\Models\Comment::query()->forceCreate([
            'post_id' => $post->id,
            'content' => 'Old comment',
            'is_anonymous' => true,
            'status' => 1,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $newComment = \App\Models\Comment::query()->forceCreate([
            'post_id' => $post->id,
            'content' => 'New comment',
            'is_anonymous' => true,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson("/api/feed?mahala_ids={$mahala->id}")
            ->assertOk()
            ->assertJsonPath('data.0.comments.0.id', $newComment->id);
    }

    public function test_it_loads_startup_topics_and_first_feed_page_for_current_mahalas(): void
    {
        $mahala = $this->createMahala();

        Topic::query()->create([
            'mahala_id' => $mahala->id,
            'name' => 'Glavna',
            'slug' => 'glavna',
            'description' => 'Glavni lokalni tok za sve oko tebe',
            'icon' => 'chatbubble-ellipses',
            'is_system' => true,
        ]);

        foreach (range(1, 12) as $index) {
            \App\Models\Post::query()->create([
                'topic_id' => 'glavna',
                'mahala_id' => $mahala->id,
                'content' => "Startup feed post {$index}",
                'is_anonymous' => true,
                'status' => 1,
                'hidden' => false,
            ]);
        }

        $this->getJson("/api/startup?mahala_ids={$mahala->id}&limit=10")
            ->assertOk()
            ->assertJsonCount(1, 'data.topics')
            ->assertJsonCount(10, 'data.posts')
            ->assertJsonPath('meta.mahala_ids.0', $mahala->id)
            ->assertJsonPath('meta.scope_ids.0', $mahala->id)
            ->assertJsonPath('meta.posts.page', 1)
            ->assertJsonPath('meta.posts.limit', 10)
            ->assertJsonPath('meta.posts.total', 12)
            ->assertJsonPath('meta.posts.last_page', 2)
            ->assertJsonPath('meta.posts.has_more', true);
    }

    public function test_startup_sorts_first_feed_page_by_requested_mode(): void
    {
        $mahala = $this->createMahala();
        $users = User::factory()->count(3)->create();

        Topic::query()->create([
            'mahala_id' => $mahala->id,
            'name' => 'Glavna',
            'slug' => 'glavna',
            'description' => 'Glavni lokalni tok za sve oko tebe',
            'icon' => 'chatbubble-ellipses',
            'is_system' => true,
        ]);

        $popularPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Startup popular post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);
        $commentedPost = \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Startup commented post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);
        \App\Models\Post::query()->create([
            'topic_id' => 'glavna',
            'mahala_id' => $mahala->id,
            'content' => 'Startup newest post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($users->take(2) as $user) {
            \App\Models\PostVote::query()->forceCreate([
                'post_id' => $popularPost->id,
                'user_id' => $user->id,
                'value' => 1,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ]);
        }

        foreach (range(1, 2) as $index) {
            \App\Models\Comment::query()->forceCreate([
                'post_id' => $commentedPost->id,
                'content' => "Startup recent comment {$index}",
                'is_anonymous' => true,
                'status' => 1,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ]);
        }

        $this->getJson("/api/startup?mahala_ids={$mahala->id}&limit=10&sort=popular")
            ->assertOk()
            ->assertJsonPath('data.posts.0.id', $popularPost->id);

        $this->getJson("/api/startup?mahala_ids={$mahala->id}&limit=10&sort=commented")
            ->assertOk()
            ->assertJsonPath('data.posts.0.id', $commentedPost->id);
    }

    public function test_topic_uses_default_icon_when_icon_is_not_supplied(): void
    {
        $mahala = $this->createMahala();

        $response = $this->postJson('/api/topics', [
            'mahala_id' => $mahala->id,
            'name' => 'Servis',
            'description' => 'Lokalni servisni razgovori.',
            'status' => 1,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.icon', 'chatbubble-ellipses');
    }

    public function test_feed_post_uses_mahala_color_without_topic_record(): void
    {
        $post = \App\Models\Post::query()->create([
            'topic_id' => 'posao',
            'mahala_id' => '10871',
            'content' => 'General posao post',
            'is_anonymous' => true,
            'status' => 1,
            'hidden' => false,
        ]);

        $this->getJson('/api/feed?mahala_ids=10871')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $post->id,
                'topic_id' => 'posao',
                'color_hex' => '#2563eb',
            ]);
    }

    public function test_it_lists_topics_for_current_mahalas(): void
    {
        $firstMahala = $this->createMahala();
        $secondMahala = Mahala::query()->create([
            'id' => 'user-second-mahala',
            'name' => 'Second Mahala',
            'slug' => 'second-mahala',
            'status' => 'published',
            'privacy' => 0,
            'level' => 2,
            'latitude' => 43.86,
            'longitude' => 18.43,
            'coordinates' => [
                ['latitude' => 43.86, 'longitude' => 18.43],
                ['latitude' => 43.87, 'longitude' => 18.44],
                ['latitude' => 43.85, 'longitude' => 18.45],
            ],
            'holes' => [],
        ]);
        $outsideMahala = Mahala::query()->create([
            'id' => 'user-outside-mahala',
            'name' => 'Outside Mahala',
            'slug' => 'outside-mahala',
            'status' => 'published',
            'privacy' => 0,
            'level' => 2,
            'latitude' => 43.80,
            'longitude' => 18.40,
            'coordinates' => [
                ['latitude' => 43.80, 'longitude' => 18.40],
                ['latitude' => 43.81, 'longitude' => 18.41],
                ['latitude' => 43.79, 'longitude' => 18.42],
            ],
            'holes' => [],
        ]);

        Topic::query()->create([
            'mahala_id' => $firstMahala->id,
            'name' => 'Glavna',
            'slug' => 'glavna',
            'description' => 'Glavni lokalni tok za sve oko tebe',
            'is_system' => true,
        ]);
        Topic::query()->create([
            'mahala_id' => $secondMahala->id,
            'name' => 'Eventi',
            'slug' => 'eventi',
            'description' => 'Dešavanja, okupljanja, svirke i lokalni događaji',
        ]);
        Topic::query()->create([
            'mahala_id' => $outsideMahala->id,
            'name' => 'Outside',
            'slug' => 'outside',
            'description' => 'Outside topic',
        ]);

        $this->getJson("/api/topics/current-mahalas?mahala_ids={$firstMahala->id},{$secondMahala->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.mahala_id', $firstMahala->id)
            ->assertJsonPath('data.1.mahala_id', $secondMahala->id);
    }

    public function test_it_creates_topic_for_external_polygon_scope(): void
    {
        $response = $this->postJson('/api/topics', [
            'mahala_id' => '10871',
            'name' => 'Parking patrola',
            'description' => 'Slobodna mjesta, blokirani prolazi i brze dojave oko parkinga.',
            'status' => 1,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.mahala_id', '10871')
            ->assertJsonPath('data.slug', 'parking-patrola');

        $this->assertDatabaseHas('topics', [
            'mahala_id' => '10871',
            'slug' => 'parking-patrola',
        ]);
    }

    public function test_user_topic_slug_does_not_collide_with_general_topic_slug(): void
    {
        $response = $this->postJson('/api/topics', [
            'mahala_id' => '10871',
            'name' => 'posao',
            'description' => 'Lokalni razgovori oko poslova.',
            'status' => 1,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.mahala_id', '10871')
            ->assertJsonPath('data.slug', 'posao-2');

        $this->assertDatabaseHas('topics', [
            'mahala_id' => '10871',
            'slug' => 'posao-2',
        ]);
    }

    public function test_it_includes_sarajevo_scope_topics_for_sarajevo_polygons(): void
    {
        Topic::query()->create([
            'mahala_id' => '10871',
            'name' => 'Parking patrola',
            'slug' => 'novi-grad-parking-patrola',
            'description' => 'Slobodna mjesta, blokirani prolazi i brze dojave oko parkinga.',
        ]);
        Topic::query()->create([
            'mahala_id' => 'sarajevo-71000',
            'name' => 'Sarajevo servis',
            'slug' => 'sarajevo-servis',
            'description' => 'Gradske dojave za saobraćaj, kvarove, radove i korisne info kroz Sarajevo.',
        ]);
        Topic::query()->create([
            'mahala_id' => 'user-outside-mahala',
            'name' => 'Outside',
            'slug' => 'outside-sarajevo-scope',
            'description' => 'Outside topic',
        ]);

        $this->getJson('/api/topics/current-mahalas?mahala_ids=10871')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.mahala_id', '10871')
            ->assertJsonPath('data.1.mahala_id', 'sarajevo-71000');
    }

    private function createMahala(): Mahala
    {
        return Mahala::query()->create([
            'id' => 'user-test-mahala',
            'name' => 'Test Mahala',
            'slug' => 'test-mahala',
            'status' => 'published',
            'privacy' => 0,
            'level' => 2,
            'latitude' => 43.85,
            'longitude' => 18.42,
            'coordinates' => [
                ['latitude' => 43.85, 'longitude' => 18.42],
                ['latitude' => 43.86, 'longitude' => 18.43],
                ['latitude' => 43.84, 'longitude' => 18.44],
            ],
            'holes' => [],
        ]);
    }
}
