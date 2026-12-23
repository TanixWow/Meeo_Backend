<?php

namespace App\Http\Controllers;

use App\Models\SectionQrCode;
use App\Models\Sections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SectionQrCodeController extends Controller
{
    public function index()
    {
        return Sections::query()
            ->with([
                'qrCode' => static fn ($query) => $query
                    ->where('is_active', true)
                    ->select('id', 'section_id', 'qr_token', 'is_active', 'created_at'),
            ])
            ->orderBy('name')
            ->get(['id', 'name', 'area_id']);
    }

    public function generate(Sections $section)
    {
        $qrCode = DB::transaction(function () use ($section) {
            $lockedSection = Sections::query()
                ->whereKey($section->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $qrCode = SectionQrCode::query()
                ->where('section_id', $lockedSection->id)
                ->first();

            if (! $qrCode) {
                $qrCode = SectionQrCode::create([
                    'section_id' => $lockedSection->id,
                    'qr_token' => Str::random(64),
                    'is_active' => true,
                ]);
            } elseif (! $qrCode->is_active) {
                $qrCode->update([
                    'qr_token' => Str::random(64),
                    'is_active' => true,
                ]);
            }

            return $qrCode->load('section:id,name');
        });

        return response()->json([
            'message' => 'Section QR code is ready.',
            'qr_code' => $qrCode,
        ]);
    }
}
