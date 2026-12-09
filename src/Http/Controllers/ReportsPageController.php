<?php

namespace AmirGaberDev\BugHub\Http\Controllers;

use AmirGaberDev\BugHub\Support\HubClient;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** «بلاغات الاختبار»: this project's reports, read from the hub. */
class ReportsPageController extends Controller
{
    public function __construct(private HubClient $hub)
    {
    }

    public function index(Request $request)
    {
        $filters = array_filter($request->only(['status', 'part']));
        $reports = [];
        $error = null;
        try {
            $reports = $this->hub->get('reports', $filters + ['limit' => config('bughub.page.per_page', 50)])['data'] ?? [];
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $parts = collect(\AmirGaberDev\BugHub\Support\Meta::parts() ?: config('bughub.page.parts', []))->merge(collect($reports)->pluck('part'))->filter()->unique()->values()->all();

        return view('bughub::reports.index', ['reports' => $reports, 'parts' => $parts, 'error' => $error, 'filters' => $filters, 'layout' => config('bughub.page.layout') ?: 'bughub::layout', 'section' => config('bughub.page.layout') ? config('bughub.page.section') : 'content']);
    }

    public function show(int $id)
    {
        $report = null;
        $error = null;
        try {
            $report = $this->hub->get("reports/{$id}")['data'] ?? null;
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        abort_if(! $report && ! $error, 404);

        return view('bughub::reports.show', ['report' => $report, 'error' => $error, 'hub' => $this->hub, 'layout' => config('bughub.page.layout') ?: 'bughub::layout', 'section' => config('bughub.page.layout') ? config('bughub.page.section') : 'content']);
    }

    public function reply(Request $request, int $id)
    {
        $data = $request->validate(['body' => 'required|string|max:5000']);
        $this->safely(fn () => $this->hub->post("reports/{$id}/reply", $data));

        return $this->back($id);
    }

    public function status(Request $request, int $id)
    {
        $data = $request->validate(['status' => 'required|in:open,awaiting,fixed,closed', 'reason' => 'nullable|string|max:2000']);
        $this->safely(fn () => $this->hub->post("reports/{$id}/status", $data));

        return $this->back($id);
    }

    private function safely(\Closure $fn): void
    {
        try {
            $fn();
            session()->flash('bughub_ok', __('bughub::messages.sent'));
        } catch (\Throwable $e) {
            session()->flash('bughub_error', $e->getMessage());
        }
    }

    private function back(int $id)
    {
        return redirect()->route(\AmirGaberDev\BugHub\BugHub::pageRoute('show'), $id);
    }
}
