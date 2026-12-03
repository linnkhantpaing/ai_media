<?php

namespace App\Http\Controllers\Brand;

use App\Exceptions\MediaFailure;
use App\Http\Controllers\Controller;
use App\Models\MediaProject;
use App\Models\MusicTrack;
use App\Services\Brand\MusicLibrary;
use App\Services\Brand\PostKits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Post captions of a finished export, and listening to background music before choosing it. */
class PostKitController extends Controller
{
    public function __construct(private PostKits $kits) {}

    public function show(Request $request, string $mediaProject): JsonResponse
    {
        return response()->json(['postKit' => $this->kits->present($this->owned($request, $mediaProject))]);
    }

    public function regenerate(Request $request, string $mediaProject): JsonResponse
    {
        $data = $request->validate(['language' => ['required', Rule::in(PostKits::LANGUAGES)]]);
        $project = $this->owned($request, $mediaProject);
        try {
            $this->kits->regenerate($project, $data['language']);
        } catch (MediaFailure $failure) {
            return response()->json(['code' => $failure->reason, 'message' => $failure->reason], $failure->reason === 'post_kit_limit' ? 429 : 409);
        }

        return response()->json(['postKit' => $this->kits->present($project)]);
    }

    public function music(MusicTrack $track, MusicLibrary $library): BinaryFileResponse
    {
        abort_unless($track->active, 404);

        return $library->response($track);
    }

    private function owned(Request $request, string $id): MediaProject
    {
        return MediaProject::where('user_id', $request->user()->id)->findOrFail($id);
    }
}
