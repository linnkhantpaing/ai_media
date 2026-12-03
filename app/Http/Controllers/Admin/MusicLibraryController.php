<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MusicTrack;
use App\Services\Brand\MusicLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Admin → Settings → Background Music: licensed tracks customers can put under their videos. */
class MusicLibraryController extends Controller
{
    public function __construct(private MusicLibrary $library) {}

    public function index(): Response
    {
        return Inertia::render('admin/music', ['tracks' => $this->library->all(), 'moods' => MusicLibrary::MOODS,
            'endpoints' => ['upload' => route('admin.music.upload', absolute: false), 'track' => route('admin.music.update', ['track' => '__ID__'], absolute: false)]]);
    }

    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:40960', 'mimetypes:audio/mpeg,audio/mp3,audio/mp4,audio/x-m4a,audio/aac,audio/wav,audio/x-wav,audio/wave,audio/ogg,video/mp4,application/octet-stream'],
            'title' => ['required', 'string', 'max:80'], 'mood' => ['required', Rule::in(MusicLibrary::MOODS)],
        ]);
        $this->library->upload($request->user(), $request->file('file'), trim($data['title']), $data['mood']);

        return response()->json(['tracks' => $this->library->all()], 201);
    }

    public function update(Request $request, MusicTrack $track): JsonResponse
    {
        $data = $request->validate(['title' => ['sometimes', 'string', 'max:80'], 'mood' => ['sometimes', Rule::in(MusicLibrary::MOODS)], 'active' => ['sometimes', 'boolean'], 'sort' => ['sometimes', 'integer', 'min:0', 'max:100000']]);
        $this->library->update($request->user(), $track, $data);

        return response()->json(['tracks' => $this->library->all()]);
    }

    public function destroy(Request $request, MusicTrack $track): JsonResponse
    {
        $this->library->delete($request->user(), $track);

        return response()->json(['tracks' => $this->library->all()]);
    }

    public function file(MusicTrack $track): BinaryFileResponse
    {
        return $this->library->response($track);
    }
}
