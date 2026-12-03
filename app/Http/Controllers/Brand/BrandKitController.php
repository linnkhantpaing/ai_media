<?php

namespace App\Http\Controllers\Brand;

use App\Http\Controllers\Controller;
use App\Models\MediaProject;
use App\Services\Brand\BrandKits;
use App\Services\Brand\OutroPreviews;
use App\Services\Brand\OutroTemplates;
use App\Support\MediaSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Preferences → Brand Kit: logo, channel name, button labels, backgrounds, end card and mark defaults. */
class BrandKitController extends Controller
{
    public function __construct(private BrandKits $kits) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['brand' => $this->kits->present($request->user())]);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'handle' => ['nullable', 'string', 'max:40'],
            'like_label' => ['nullable', 'string', 'max:24'],
            'follow_label' => ['nullable', 'string', 'max:24'],
            'defaults' => ['required', 'array:mark,corner,size,opacity,outro,outro_design'],
            ...OutroTemplates::rules('defaults.outro_design'),
            'defaults.mark' => ['required', Rule::in(MediaSettings::BRAND_MARKS)],
            'defaults.corner' => ['required', Rule::in(MediaSettings::BRAND_CORNERS)],
            'defaults.size' => ['required', Rule::in(MediaSettings::BRAND_SIZES)],
            'defaults.opacity' => ['required', 'numeric', 'between:0.1,1'],
            'defaults.outro' => ['required', 'boolean'],
        ]);
        $this->kits->save($request->user(), $data);

        return $this->show($request);
    }

    public function saveLogo(Request $request): JsonResponse
    {
        $request->validate(['logo' => ['required', 'file', 'max:5120', 'mimetypes:image/png,image/jpeg,image/webp']]);
        $this->kits->saveLogo($request->user(), $request->file('logo'));

        return $this->show($request);
    }

    public function removeLogo(Request $request): JsonResponse
    {
        $this->kits->removeLogo($request->user());

        return $this->show($request);
    }

    public function logo(Request $request): BinaryFileResponse
    {
        return $this->kits->logoResponse($request->user());
    }

    public function saveBackground(Request $request): JsonResponse
    {
        $request->validate(['background' => ['required', 'file', 'max:10240', 'mimetypes:image/png,image/jpeg,image/webp']]);
        $this->kits->saveBackground($request->user(), $request->file('background'));

        return $this->show($request);
    }

    public function removeBackground(Request $request, string $background): JsonResponse
    {
        $this->kits->removeBackground($request->user(), $background);

        return $this->show($request);
    }

    public function background(Request $request, string $background): BinaryFileResponse
    {
        return $this->kits->backgroundResponse($request->user(), $background);
    }

    /** Renders the end card with the customer's logo and texts (a few seconds, small size). */
    public function preview(Request $request, OutroPreviews $previews): JsonResponse
    {
        $data = $request->validate(['design' => ['required', 'array'], ...OutroTemplates::rules('design'), 'vertical' => ['sometimes', 'boolean'], 'project' => ['sometimes', 'nullable', 'uuid']]);
        $project = isset($data['project']) ? MediaProject::where('user_id', $request->user()->id)->find($data['project']) : null;

        return response()->json(['url' => $previews->render($request->user(), $data['design'], (bool) ($data['vertical'] ?? false), $project)]);
    }

    public function previewFile(Request $request, string $file): BinaryFileResponse
    {
        $path = OutroPreviews::DIRECTORY.'/'.$request->user()->id.'/'.$file;
        abort_unless(preg_match('/^[a-f0-9]{40}\.mp4$/', $file) && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, max-age=86400']);
    }
}
