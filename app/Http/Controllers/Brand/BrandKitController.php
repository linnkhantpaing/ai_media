<?php

namespace App\Http\Controllers\Brand;

use App\Http\Controllers\Controller;
use App\Services\Brand\BrandKits;
use App\Services\Brand\OutroCard;
use App\Support\MediaSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Preferences → Brand Kit: the customer's logo, channel name, outro line and mark defaults. */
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
            'outro_text' => ['nullable', 'string', 'max:80'],
            'like_label' => ['nullable', 'string', 'max:24'],
            'follow_label' => ['nullable', 'string', 'max:24'],
            'defaults' => ['required', 'array:mark,corner,size,opacity,outro,outro_style,outro_color'],
            'defaults.outro_style' => ['sometimes', Rule::in(OutroCard::STYLES)],
            'defaults.outro_color' => ['sometimes', 'regex:/^#[a-fA-F0-9]{6}$/'],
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
}
