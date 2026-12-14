<?php

namespace App\Http\Controllers\Api\V1\Community;

use App\Enums\PostKind;
use App\Http\Controllers\Controller;
use App\Models\CommunityCategory;
use App\Models\CommunityComment;
use App\Models\CommunityFollow;
use App\Models\CommunityLike;
use App\Models\CommunityPost;
use App\Models\CommunityPostAttachment;
use App\Models\User;
use App\Rules\ChatFile;
use App\Services\Community\Community;
use App\Services\Community\CommunityPayloads;
use App\Services\Messaging\MessageFiles;
use App\Services\Moderation\Moderation;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The advocate community (Phase 14, docs/MESSAGING_AND_COMMUNITY.md): feed with categories, kinds,
 * search, following, bookmarks and trending; posts with files; comments and replies; likes; follows;
 * accepted answers; guidelines. Advocates only.
 */
class CommunityController extends Controller
{
    public function __construct(
        private readonly Community $community,
        private readonly CommunityPayloads $payloads,
        private readonly MessageFiles $files,
    ) {}

    public function overview(Request $request, Moderation $moderation): JsonResponse
    {
        $locale = app()->getLocale();
        $guidelines = $moderation->guidelines();

        return ApiResponse::success([
            'categories' => CommunityCategory::query()->where('is_active', true)->orderBy('position')->get()
                ->map(fn ($c) => $this->payloads->category($c, $locale))->values(),
            'guidelines' => [
                'text' => $locale === 'hi' ? ($guidelines->guidelines_hi ?: $guidelines->guidelines_en) : ($guidelines->guidelines_en ?: $guidelines->guidelines_hi),
                'version' => (int) $guidelines->guidelines_version,
            ],
            'limits' => [
                'max_title' => (int) config('legalworkspace.community.max_title'),
                'max_body' => (int) config('legalworkspace.community.max_body'),
                'max_comment' => (int) config('legalworkspace.community.max_comment'),
                'max_files' => (int) config('legalworkspace.community.max_files'),
            ],
            'me' => $this->payloads->advocate($request->user(), $request->user()),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['nullable', 'string', 'max:60'],
            'kind' => ['nullable', Rule::in(PostKind::values())],
            'q' => ['nullable', 'string', 'max:100'],
            'author' => ['nullable', 'uuid'],
            'scope' => ['nullable', Rule::in(['all', 'following', 'bookmarked', 'mine'])],
            'sort' => ['nullable', Rule::in(['latest', 'trending', 'top'])],
        ]);
        $me = $request->user();
        $page = $this->community->feed($me, $filters)->paginate(Paginated::perPage($request));
        $flags = $this->payloads->flags($me, collect($page->items()));

        return ApiResponse::success(Paginated::make($page, fn (CommunityPost $post) => $this->payloads->post($post, $me, $flags)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->postRules(true) + [
            'files' => ['nullable', 'array', 'max:'.(int) config('legalworkspace.community.max_files')],
            'files.*' => [new ChatFile('community')],
            'no_client_details' => ['accepted'],
        ]);
        $me = $request->user();
        $post = $this->community->create($me, $data, $request->file('files', []));

        return ApiResponse::success($this->payloads->post($post->load(['author', 'category', 'attachments']), $me, detail: true), status: 201);
    }

    public function show(Request $request, string $post): JsonResponse
    {
        $me = $request->user();

        return ApiResponse::success($this->payloads->post($this->community->find($me, $post), $me, detail: true));
    }

    public function update(Request $request, string $post): JsonResponse
    {
        $data = $request->validate($this->postRules(false) + ['no_client_details' => ['accepted']]);
        $me = $request->user();
        $model = $this->community->update($me, $this->community->find($me, $post), $data);

        return ApiResponse::success($this->payloads->post($model->refresh(), $me, detail: true));
    }

    public function destroy(Request $request, string $post): JsonResponse
    {
        $me = $request->user();
        $this->community->delete($me, $this->community->find($me, $post));

        return ApiResponse::success(null);
    }

    public function like(Request $request, string $post): JsonResponse
    {
        $me = $request->user();
        $model = $this->community->find($me, $post);

        return ApiResponse::success($this->community->like($me, 'post', $model->id, $request->isMethod('post')));
    }

    public function bookmark(Request $request, string $post): JsonResponse
    {
        $me = $request->user();

        return ApiResponse::success(['bookmarked' => $this->community->bookmark($me, $this->community->find($me, $post), $request->isMethod('post'))]);
    }

    public function comments(Request $request, string $post): JsonResponse
    {
        $me = $request->user();
        $model = $this->community->find($me, $post);
        $comments = $this->community->comments($model)->with('parent')->get();
        $liked = CommunityLike::query()->where('user_id', $me->id)->where('likeable_type', 'comment')
            ->whereIn('likeable_id', $comments->pluck('id'))->pluck('likeable_id')->flip()->map(fn () => true)->all();

        return ApiResponse::success(['items' => $comments->map(fn (CommunityComment $c) => $this->payloads->comment($c, $me, $liked))->values()]);
    }

    public function storeComment(Request $request, string $post): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.(int) config('legalworkspace.community.max_comment')],
            'parent' => ['nullable', 'uuid'],
        ]);
        $me = $request->user();
        $comment = $this->community->comment($me, $this->community->find($me, $post), $data['body'], $data['parent'] ?? null);

        return ApiResponse::success($this->payloads->comment($comment->load('author', 'parent'), $me), status: 201);
    }

    public function updateComment(Request $request, string $comment): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:'.(int) config('legalworkspace.community.max_comment')]]);
        $me = $request->user();
        $model = $this->community->updateComment($me, $this->community->findComment($me, $comment), $data['body']);

        return ApiResponse::success($this->payloads->comment($model, $me));
    }

    public function destroyComment(Request $request, string $comment): JsonResponse
    {
        $me = $request->user();
        $this->community->deleteComment($me, $this->community->findComment($me, $comment));

        return ApiResponse::success(null);
    }

    public function likeComment(Request $request, string $comment): JsonResponse
    {
        $me = $request->user();
        $model = $this->community->findComment($me, $comment);

        return ApiResponse::success($this->community->like($me, 'comment', $model->id, $request->isMethod('post')));
    }

    public function accept(Request $request, string $post): JsonResponse
    {
        $data = $request->validate(['comment' => ['nullable', 'uuid']]);
        $me = $request->user();
        $model = $this->community->find($me, $post);
        $comment = ! empty($data['comment']) ? $this->community->findComment($me, $data['comment']) : null;

        return ApiResponse::success($this->payloads->post($this->community->accept($me, $model, $comment), $me, detail: true));
    }

    public function advocate(Request $request, string $advocate): JsonResponse
    {
        return ApiResponse::success($this->payloads->advocate($this->community->advocate($advocate), $request->user()));
    }

    public function follow(Request $request, string $advocate): JsonResponse
    {
        $me = $request->user();
        $this->community->follow($me, $this->community->advocate($advocate), $request->isMethod('post'));

        return ApiResponse::success($this->payloads->advocate($this->community->advocate($advocate), $me));
    }

    public function following(Request $request): JsonResponse
    {
        $me = $request->user();
        $ids = CommunityFollow::query()->where('follower_id', $me->id)->pluck('followed_id');
        $users = User::query()->whereIn('id', $ids)->where('status', 'active')->orderBy('name')->get();

        return ApiResponse::success(['items' => $users->map(fn ($u) => $this->payloads->author($u))->values()]);
    }

    public function attachment(Request $request, string $file): StreamedResponse
    {
        $attachment = CommunityPostAttachment::query()->where('uuid', $file)->first();
        if ($attachment === null) {
            throw (new ModelNotFoundException)->setModel(CommunityPostAttachment::class);
        }
        $this->community->find($request->user(), $attachment->post->uuid);

        return $this->files->response($attachment->disk, $attachment->path, $attachment->mime_type, $attachment->original_name, ! $request->boolean('download'));
    }

    /** @return array<string, array<int, mixed>> */
    private function postRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'category' => [$required, 'string', 'max:60'],
            'kind' => [$required, Rule::in(PostKind::values())],
            'title' => [$required, 'string', 'min:5', 'max:'.(int) config('legalworkspace.community.max_title')],
            'body' => [$required, 'string', 'min:10', 'max:'.(int) config('legalworkspace.community.max_body')],
        ];
    }
}
