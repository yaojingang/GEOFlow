<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LeadForm;
use App\Services\Admin\LeadForms;
use App\Support\AdminWeb;
use App\Support\Lead\LeadFormFields;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LeadFormController extends Controller
{
    public function index(Request $request): View
    {
        return view('admin.lead-forms.index', [
            'pageTitle' => __('admin.lead_forms.page_title'),
            'activeMenu' => $this->activeMenu(),
            'adminSiteName' => AdminWeb::siteName(),
            'backUrl' => $this->backUrl(),
            'backLabel' => $this->backLabel(),
            ...app(LeadForms::class)->index($request->integer('page', 1)),
        ]);
    }

    public function create(): View
    {
        return view('admin.lead-forms.form', [
            'pageTitle' => __('admin.lead_forms.create_title'),
            'activeMenu' => $this->activeMenu(),
            'adminSiteName' => AdminWeb::siteName(),
            'leadForm' => null,
            'fields' => old('fields', LeadFormFields::defaultFields()),
            'formAction' => route('admin.lead-forms.store'),
            'method' => 'POST',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        LeadForm::query()->create(app(LeadForms::class)->payload($request));

        return redirect()->route('admin.lead-forms.index')->with('message', __('admin.lead_forms.message.created'));
    }

    public function edit(int $formId): View
    {
        $leadForm = LeadForm::query()->whereKey($formId)->firstOrFail();

        return view('admin.lead-forms.form', [
            'pageTitle' => __('admin.lead_forms.edit_title'),
            'activeMenu' => $this->activeMenu(),
            'adminSiteName' => AdminWeb::siteName(),
            'leadForm' => $leadForm,
            'fields' => old('fields', $leadForm->normalizedFields()),
            'formAction' => route('admin.lead-forms.update', ['formId' => $leadForm->id]),
            'method' => 'PUT',
        ]);
    }

    public function update(int $formId, Request $request): RedirectResponse
    {
        $leadForm = LeadForm::query()->whereKey($formId)->firstOrFail();
        $leadForm->update(app(LeadForms::class)->payload($request, $leadForm));

        return redirect()->route('admin.lead-forms.index')->with('message', __('admin.lead_forms.message.updated'));
    }

    public function toggleStatus(int $formId): RedirectResponse
    {
        $leadForm = LeadForm::query()->whereKey($formId)->firstOrFail();
        $leadForm->update([
            'status' => $leadForm->isActive() ? LeadForm::STATUS_INACTIVE : LeadForm::STATUS_ACTIVE,
        ]);

        return back()->with('message', __('admin.lead_forms.message.status_updated'));
    }

    public function destroy(int $formId): RedirectResponse
    {
        if (! app(LeadForms::class)->delete($formId)) {
            return back()->withErrors(__('admin.lead_forms.error.delete_with_submissions'));
        }

        return redirect()->route('admin.lead-forms.index')->with('message', __('admin.lead_forms.message.deleted'));
    }

    private function activeMenu(): string
    {
        return auth('admin')->user()?->canManageProtectedWorkflows() === true
            ? 'distribution'
            : 'analytics';
    }

    private function backUrl(): string
    {
        return auth('admin')->user()?->canManageProtectedWorkflows() === true
            ? route('admin.distribution.index')
            : route('admin.analytics');
    }

    private function backLabel(): string
    {
        return auth('admin')->user()?->canManageProtectedWorkflows() === true
            ? __('admin.distribution.default_site.back')
            : __('admin.growth_center.back');
    }
}
