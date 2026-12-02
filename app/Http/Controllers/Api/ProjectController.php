<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\ProjectAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    public function index(Request $request, ProjectAccessService $projects): JsonResponse
    {
        $customer = $request->user('sanctum');

        return response()->json([
            'data' => $projects->projectsFor($customer)
                ->filter(fn (Project $project) => $projects->canViewVms($project, $customer))
                ->map(fn (Project $project) => [
                    'uuid' => $project->uuid,
                    'name' => $project->name,
                    'role' => $projects->role($project, $customer),
                    'can_manage_vms' => $projects->canManageVms($project, $customer),
                    'can_view_billing' => $projects->canViewBilling($project, $customer),
                ])->values(),
            'meta' => ['request_id' => $request->attributes->get('api_request_id')],
        ]);
    }
}
