<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PlanCatalogDocumentationController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless(
            ctype_digit($request->query('expires', ''))
                && $request->query('revision') === config('plan-catalog.docs_revision'),
            403,
        );

        return response()->view('plan-catalog-docs', [
            'endpoint' => route('api.v1.plans.index'),
        ], 200, [
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
