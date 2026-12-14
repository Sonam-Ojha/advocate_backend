<?php

namespace App\Http\Controllers\Api\V1\Content;

use App\Enums\CmsPageKey;
use App\Enums\CmsPageStatus;
use App\Http\Controllers\Controller;
use App\Models\CmsPageVersion;
use App\Services\Cms\CmsPages;
use App\Services\Cms\CmsPayloads;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Public, read-only CMS pages (Phase 16, D10): published versions only, no sign-in, `?locale=en|hi` (default: the request
 * language), cacheable (`Cache-Control: public`, ETag). Drafts, archived versions and admin names are never returned.
 */
class PageController extends Controller
{
    public function __construct(
        private readonly CmsPages $pages,
        private readonly CmsPayloads $payloads,
    ) {}

    /** GET /api/v1/pages — the keys that have a published page, with their titles. */
    public function index(Request $request): JsonResponse
    {
        $locale = $this->locale($request);
        $published = CmsPageVersion::query()->where('status', CmsPageStatus::Published->value)->get()->keyBy(fn (CmsPageVersion $v) => $v->page_key->value);
        $items = collect(CmsPageKey::cases())
            ->filter(fn (CmsPageKey $k) => $published->has($k->value))
            ->map(function (CmsPageKey $k) use ($published, $locale) {
                $payload = $this->payloads->forPublic($published[$k->value], $locale);
                unset($payload['body']);

                return $payload;
            })->values()->all();

        return $this->cached($request, ApiResponse::success(['items' => $items]), sha1(json_encode($items) ?: ''));
    }

    /** GET /api/v1/pages/{key}?locale=hi */
    public function show(Request $request, string $key): JsonResponse
    {
        $locale = $this->locale($request);
        $version = $this->pages->published(CmsPageKey::from($key));
        if ($version === null) {
            return ApiResponse::error(__('cms.errors.not_published'), 'page_not_found', 404);
        }

        return $this->cached($request, ApiResponse::success($this->payloads->forPublic($version, $locale)), $version->uuid.':'.$locale);
    }

    private function locale(Request $request): string
    {
        $data = $request->validate(['locale' => ['nullable', Rule::in(['en', 'hi'])]]);

        return $data['locale'] ?? (app()->getLocale() === 'hi' ? 'hi' : 'en');
    }

    private function cached(Request $request, JsonResponse $response, string $etag): JsonResponse
    {
        $seconds = max(0, (int) config('legalworkspace.content.cms.public_cache_seconds', 300));
        $response->setPublic()->setMaxAge($seconds);
        $response->setEtag(sha1($etag));
        $response->headers->set('Vary', 'Accept-Language');
        $response->isNotModified($request);

        return $response;
    }
}
