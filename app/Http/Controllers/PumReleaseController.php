<?php

namespace App\Http\Controllers;

use App\Models\PumRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class PumReleaseController extends Controller
{
    /**
     * Display pending releases for current user
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        
        $query = PumRequest::with(['requester', 'workflow.steps', 'approvals.step', 'approvals.approver'])
            ->where(function ($q) {
                $q->where('status', PumRequest::STATUS_PENDING)
                  ->orWhere('status', PumRequest::STATUS_APPROVED)
                  ->orWhere('status', PumRequest::STATUS_REJECTED)
                  ->orWhere('status', PumRequest::STATUS_FULFILLED);
            })
            ->whereHas('approvals', function ($q) use ($user) {
                $q->whereHas('step', function ($sq) {
                    $sq->where('type', \App\Models\PumApprovalStep::TYPE_RELEASE);
                })->where(function ($subQ) use ($user) {
                    // Approval release yang masih pending atau sudah di-action oleh user ini
                    $subQ->where('status', 'pending')
                         ->orWhere('approver_id', $user->id);
                });
            });

        // Apply filters
        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('code', 'like', "%{$request->search}%")
                  ->orWhereHas('requester', function ($q) use ($request) {
                      $q->where('name', 'like', "%{$request->search}%");
                  });
            });
        }

        if ($request->date_from) {
            $query->whereDate('request_date', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('request_date', '<=', $request->date_to);
        }

        $allRequests = $query->orderBy('created_at', 'desc')->get();
        
        Log::debug('[PumRelease] user=' . $user->id . ' allRequests=' . $allRequests->count());

        $requests = $allRequests->filter(function ($pumRequest) use ($user) {
            // Include if current step is a release step and user can action it
            $isCurrentReleaseStep = false;
            if (in_array($pumRequest->status, [PumRequest::STATUS_PENDING, PumRequest::STATUS_APPROVED], true)) {
                $currentApproval = $pumRequest->getCurrentApproval();
                $isCurrentReleaseStep = $currentApproval
                    && $currentApproval->step
                    && $currentApproval->step->type === \App\Models\PumApprovalStep::TYPE_RELEASE
                    && $pumRequest->canBeApprovedBy($user);
            }

            // Include if user has already actioned a release step on this request
            // Use (int) cast to avoid === strict type mismatch (DB string vs PHP int)
            $myReleaseAction = $pumRequest->approvals
                ->filter(function ($approval) use ($user) {
                    return (int) $approval->approver_id === (int) $user->id
                        && in_array($approval->status, ['approved', 'rejected'])
                        && $approval->step
                        && $approval->step->type === \App\Models\PumApprovalStep::TYPE_RELEASE;
                })
                ->last();

            if (!$isCurrentReleaseStep && !$myReleaseAction) {
                return false;
            }

            // Status release menurut user: pending (menunggu), approved (disetujui), rejected (ditolak)
            $pumRequest->release_status = $isCurrentReleaseStep ? 'pending' : $myReleaseAction->status;

            return true;
        })->values();

        Log::debug('[PumRelease] filtered=' . $requests->count() . ' ids=' . $requests->pluck('id')->join(','));

        // Summary dihitung dari seluruh request yang eligible (sebelum filter status)
        $summary = [
            'pending' => $requests->where('release_status', 'pending')->count(),
            'approved' => $requests->where('release_status', 'approved')->count(),
            'rejected' => $requests->where('release_status', 'rejected')->count(),
        ];

        // Filter berdasarkan status release (default: pending/menunggu, 'all' = semua status)
        $statusFilter = $request->get('status') ?: 'pending';
        if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
            $requests = $requests->where('release_status', $statusFilter)->values();
        }

        $page = $request->get('page', 1);
        $perPage = 15;
        $total = $requests->count();
        $paginatedRequests = new \Illuminate\Pagination\LengthAwarePaginator(
            $requests->forPage($page, $perPage),
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('pum.releases.index', [
            'requests' => $paginatedRequests,
            'summary' => $summary
        ]);
    }
}
