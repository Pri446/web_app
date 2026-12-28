<?php

namespace App\Exceptions;

use App\Http\Middleware\PreventClickjacking;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;
use Redirect;

use Illuminate\Http\Exceptions\PostTooLargeException;
class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'export_password',
        'application_export_password',
        'property_tax_export_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }
            
    public function render($request, Throwable $exception)
    {
        if ($exception instanceof \PDOException) {
            $response = $this->serverErrorResponse($request);
        } elseif ($exception instanceof PostTooLargeException) {
             $response = redirect()->back()->with('error', 'The uploaded file is too large. Please upload a file smaller than the allowed size.' ); // 413 Payload Too Large
        } else {
            $response = parent::render($request, $exception);
            if ($response->getStatusCode() === 500 &&
                str_starts_with((string) $request->route()?->getAction('controller'), \App\Http\Controllers\Fsm\KpiDashboardController::class . '@')) {
                $response = $this->serverErrorResponse($request);
            }
        }

        $response->prepare($request);

        return app(PreventClickjacking::class)->applyHeaders($response);
    }

    private function serverErrorResponse($request)
    {
        return $request->expectsJson()
            ? response()->json(['message' => __('Server Error')], 500)
            : response()->view('errors.500', [], 500);
    }
}
