<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

class GISPrintController extends Controller
{
public function print(Request $request)
{
    $request->validate([
        'spec' => ['required', 'array'],
        'spec.layout' => ['required', 'string'],
        'spec.layers' => ['required', 'array'],
        'spec.pages' => ['required', 'array'],
    ]);

    // MapFish layouts use additional fields from the print specification.
    $spec = $request->input('spec');

    foreach ($spec['layers'] as &$entry) {
    foreach (($entry['layers'] ?? []) as $index => $layer) {
        $parts = explode(':', $layer, 2);
        $layerName = count($parts) === 2 ? $parts[1] : $parts[0];

        $config = config("gis.layers.$layerName");
        abort_unless($config, 403, 'Layer is not allowed.');

        if (!empty($config['permission'])) {
            abort_unless(
                $request->user()->can($config['permission']),
                403
            );
        }

        $entry['layers'][$index] =
    config('services.geoserver.workspace') . ':' . $layerName;
    }

    if (($entry['type'] ?? null) === 'WMS') {
        $wmsUrl = config('services.mapfish.wms_url')
            ?: rtrim(config('services.geoserver.url'), '/') . '/wms';
        $entry['baseURL'] = $wmsUrl . '?authkey=' . urlencode(config('services.geoserver.auth_key'));
    }
}

unset($entry);

foreach (($spec['pages'] ?? []) as $index => $page) {
    $spec['pages'][$index]['comment'] = $page['comment'] ?? $spec['description'] ?? '';
}

    $printUrl = config('services.mapfish.print_url');

    try {
        $response = Http::withBody(json_encode($spec, JSON_THROW_ON_ERROR), 'application/json')
            ->timeout(180)
            ->post($printUrl);
    } catch (ConnectionException $exception) {
        Log::error('GIS print service connection failed', [
            'message' => $exception->getMessage(),
        ]);

        return response()->json([
            'message' => 'The map printing service is unavailable.',
        ], 502);
    }

    if (!$response->successful()) {
        Log::error('GIS print service returned an error', [
            'status' => $response->status(),
        ]);

        return response()->json([
            'message' => 'The map printing service returned an error.',
            'status' => $response->status(),
        ], 502);
    }

    return response($response->body(), 200)
        ->header('Content-Type', 'application/pdf')
        ->header(
            'Content-Disposition',
            'attachment; filename="IMIS-Map.pdf"'
        )
        ->header('Cache-Control', 'private, no-store');
}
}
