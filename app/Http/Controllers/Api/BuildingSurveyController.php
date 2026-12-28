<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BuildingInfo\BuildingSurveyRequest;
use App\Http\Requests\Fsm\ContainmentSurveyRequest;
use App\Http\Requests\UtilityInfo\CreateSewerConnectionRequest;

use App\Models\UtilityInfo\SewerLine;
use App\Models\BuildingInfo\Building;
use App\Models\SewerConnection\SewerConnection;
use App\Models\BuildingInfo\BuildingSurvey;
use App\Models\BuildingInfo\WmsLink;
use App\Models\Fsm\ContainmentSurvey;
use App\Services\Api\MobileBuildingPresenter;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;

use DOMDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class BuildingSurveyController extends Controller
{
    private MobileBuildingPresenter $mobileBuildingPresenter;

    public function __construct(
        MobileBuildingPresenter $mobileBuildingPresenter
    ) {
        $this->mobileBuildingPresenter = $mobileBuildingPresenter;
    }

    public function getBuildingWms(){
        return $this->getWmsLink("buildings");
    }

    public function getContainmentWms(){
        return $this->getWmsLink("containments");
    }

    public function getWardWms(){
        return $this->getWmsLink("wards");
    }

    public function getRoadWms(){
        return $this->getWmsLink("roads");
    }
    
   

    public function getBuildingCodes()
    {
        try {   
            $buildingCodes = Building::whereNull('deleted_at')->pluck('bin');
            
            if ($buildingCodes->isEmpty()) {
                return response()->json([
                    'status' => 404,
                    'message' => __('No building codes found.'),
                ], 404);
            }
            
            return response()->json([
                'status' => 200,
                'message' => __('Building codes fetched successfully.'),
                'data' => $buildingCodes,
               
            ]);
        } catch(\Exception $e) {
            return response()->json([
                'status' => 500,
                'error' => $this->surveyErrorMessage($e)
            ], 500);
        }
    }

     public function locateBuildingByPoint(Request $request): JsonResponse
    {


        $validator = Validator::make($request->all(), [
            'lat' => 'required|numeric',
            'lng' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $lat = $request->lat;
            $lng = $request->lng;

            $workspace = config('services.geoserver.workspace');
           $geoserverUrl = rtrim(
                    config('services.geoserver.url'),
                    '/'
                );

            $response = Http::timeout(20)->get($geoserverUrl . '/wfs', [
                'service'      => 'WFS',
                'version'      => '1.0.0',
                'request'      => 'GetFeature',
                'typeName'     => $workspace . ':buildings_layer',
                'outputFormat' => 'application/json',
                'CQL_FILTER'   => "INTERSECTS(geom,POINT($lng $lat))",
                // Server-side only; never send this from mobile/browser.
                'authkey' => config('services.geoserver.auth_key'),
            ]);

            if (!$response->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to query GeoServer.',
                    'response_body' => $response->body(),
                ], 500);
            }

            $geojson = $response->json();

            if (
                !isset($geojson['features']) ||
                !is_array($geojson['features']) ||
                count($geojson['features']) === 0
            ) {
                return response()->json([
                    'success' => true,
                    'message' => 'No building found at this location.',
                    'data' => [
                        'found' => false,
                        'lat' => (float) $lat,
                        'lng' => (float) $lng,
                        'building' => null,
                        'containments' => [],
                    ],
                ]);
            }

            $feature = $geojson['features'][0];
            $props = $feature['properties'] ?? [];

            $bin = $props['bin'] ?? null;

            if (!$bin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Building found but BIN is missing.',
                    'data' => [
                        'found' => true,
                        'lat' => (float) $lat,
                        'lng' => (float) $lng,
                        'building' => $props,
                        'containments' => [],
                    ],
                ], 500);
            }

            return $this->buildBuildingInfoResponse($bin, $props, $lat, $lng);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => $this->surveyErrorMessage($th),
            ], 500);
        }
    }

    private function buildBuildingInfoResponse(string $bin, array $props, $lat, $lng): JsonResponse
    {
        $building = Building::with(['Owners', 'StructureType', 'containments.containmentType'])
            ->where('bin', $bin)->first();

        if (!$building) {
            return response()->json([
                'success' => false,
                'message' => 'Building is in GeoServer but not in the database.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Building found at this location.',
            'data' => [
                'found' => true,
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'building' => [
                    'bin' => $building->bin,
                    'owner_name' => $this->mobileBuildingPresenter
                        ->ownerName($building),
                    'ward' => $building->ward,
                    'house_number' => $building->house_number,
                    'road_code' => $building->road_code,
                    'floor_count' => $building->floor_count,
                    'structure_type' => optional($building->StructureType)->type,
                ],
                'containments' => $building->containments->map(fn ($c) => [
                    'id' => $c->id,                                  // e.g. "C009026"
                    'type' => optional($c->containmentType)->type,
                    'size' => $c->size,
                    'construction_date' => $c->construction_date,
                ])->values(),
            ],
        ]);
    }

    public function getSewerCodes()
    {
        try {   
            $sewerCodes = SewerLine::whereNull('deleted_at')->pluck('code');
            
            if ($sewerCodes->isEmpty()) {
                return response()->json([
                    'status' => 404,
                    'message' => __('No sewer codes found.'),
                ], 404);
            }
            
            return response()->json([
                'status' => 200,
                'message' => __('Sewer codes fetched successfully.'),
                'data' => $sewerCodes,
               
            ]);
        } catch(\Exception $e) {
            return response()->json([
                'status' => 500,
                'error' => $this->surveyErrorMessage($e)
            ], 500);
        }
    }
    function innerHTML(\DOMElement $element)
    {
        $doc = $element->ownerDocument;
        $html = '<Polygon>';

        foreach ($element->childNodes as $node) {
            $html .= $doc->saveHTML($node);
        }

        $html .= '</Polygon>';

        return $html;
    }

    public function saveBuilding(BuildingSurveyRequest $request){
        $buildingSurvey = null;
        try {
            if ($request->validated()){
                $buildingSurvey = BuildingSurvey::create($request->all());
                
                $buildingSurvey->user_id= Auth::id();
                $kml = $request->kml;

                if (!$kml) {
                    if ($buildingSurvey){
                        $buildingSurvey->forceDelete();
                    }
                    return response()->json([
                        'status' => false,
                        'message' => __('Kml file is required.'),
                    ], 500);
                }

                $kmlValidate = $this->validateKml($kml);

                if ($kmlValidate->getData()->status){
                    $xml = new DOMDocument();
                    $xml->load($kml);
                    $polygons = $xml->getElementsByTagName('Polygon');
                    if($polygons->length > 0) {
                        $polygonXml = $this->innerHTML($polygons[0]);
                        $isValidKml = DB::select("SELECT ST_IsValid(ST_GeomFromKML(?)) AS status", [$polygonXml]);
                        if ($isValidKml[0]->status){
                            $filename = $buildingSurvey->temp_building_code . '_' . $buildingSurvey->collected_date . '.kml';
                            $storeKml = $kml->storeAs('/public/building-survey-kml', $filename, 'local');
                            if (!$storeKml){
                                if ($buildingSurvey){
                                    $buildingSurvey->forceDelete();
                                }
                                return response()->json([
                                    'status' => false,
                                    'message' => __('Kml file couldn\'t be stored.')
                                ], 500);
                            }
                            $buildingSurvey->kml = $filename;
                            $buildingSurvey->save();
                            return response()->json([
                                'status' => true,
                                'message' => __('Building Survey is uploaded successfully.')
                            ], 200);
                        } else {
                            if ($buildingSurvey){
                                $buildingSurvey->forceDelete();
                            }
                            return response()->json([
                                'status' => false,
                                'message' => __('Kml file is invalid. Polygons shouldn\'t self-intersect.'),
                            ], 500);
                        }
                    }

                } else {
                    if ($buildingSurvey){
                        $buildingSurvey->forceDelete();
                    }
                    return $kmlValidate;
                }

            }
        } catch (\Throwable $th){
            if ($buildingSurvey){
                $buildingSurvey->forceDelete();
            }
            return response()->json([
                'status' => false,
                'message' => $this->surveyErrorMessage($th)
            ], 500);
        }
    }

    private function surveyErrorMessage(\Throwable $exception): string
    {
        if ($exception instanceof \Illuminate\Validation\ValidationException) {
            return $exception->validator->errors()->first();
        }

        report($exception);
        return __('Unable to process the survey request. Please try again later.');
    }

    public function saveContainment(ContainmentSurveyRequest $request){
        try {
            if ($request->validated()){
                $contaimentSurvey = ContainmentSurvey::create($request->all());
            }
        } catch (\Throwable $th){
            return response()->json([
                'status' => false,
                'message' => $this->surveyErrorMessage($th)
            ], 500);
        }
        return [
            'success' => true,
            'data' => '',
            'message' => __('Service Providers'),
        ];
    }
  
    /**
     * Get link of specified layer
     *
     * @return JsonResponse
     */
    public function getWmsLink($layer): JsonResponse
    {
        try {
            $wms = WmsLink::all()->where('name', '=', $layer)->pluck('link', 'name');
            return response()->json([
                'success' => true,
                'baseUrl' => url('api/gis') . '/',
                'data' => $wms,
                'bbox'    => config('constants.GEOSERVER_BBOX'),
                'width'   => config('constants.GEOSERVER_WIDTH'),
                'height'  => config('constants.GEOSERVER_HEIGHT'),
                'message' => __('WMS layer for:').$layer,
            ]);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => $this->surveyErrorMessage($th)
            ], 500);
        }
    }

    /**
     * KML Validator
     *
     * @return JsonResponse
     */
    public function validateKml($kml): JsonResponse
    {
        Validator::extend('file_extension', function ($attribute, $value, $parameters, $validator) {
            if( !in_array( $value->getClientOriginalExtension(), $parameters ) ){
                return false;
            }
            else {
                return true;
            }
        }, "{{ __('Invalid file format. The file must be a .kml file.') }}" );

        $kmlValidator = Validator::make(["kml" => $kml],[
            "kml" => 'required|file|file_extension:kml'
        ]);
        if ($kmlValidator->fails()){
            $error_messages = [];
            foreach ($kmlValidator->errors()->getMessages() as $msgs) {
                array_push($error_messages, $msgs);
            }
            return response()->json([
                'status' => false,
                'message' => $error_messages
            ], 500);
        } else {
            return response()->json([
                'status' => true,
            ], 200);
        }
    }
}
