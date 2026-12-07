<?php

namespace App\Http\Controllers;

use App\Models\AcrTemplate;
use App\Support\Acr\AcrForm;
use App\Support\MasterData\MasterDataRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ACR Templates > Design form: the grade scale, the parts and their items, and the signature lines of one template
 * (see App\Support\Acr\AcrForm). Anyone who may open ACR Templates sees it; changing it needs `edit acr templates`.
 *
 * ACRs already started keep the form they were started on, so a change here only reaches ACRs started afterwards.
 */
class AcrTemplateDesignController extends Controller
{
    private const PERMISSION = 'acr templates';

    public function edit(Request $request, int $id): Response
    {
        $template = AcrTemplate::query()->findOrFail($id);

        return Inertia::render('MasterData/AcrTemplates/Design', [
            'template' => ['id' => $template->id, 'code' => $template->code, 'name' => $template->name, 'is_active' => $template->is_active],
            'form' => $template->form(),
            'usedBy' => $template->appraisals()->count(),
            'defaults' => ['grade_scale' => AcrForm::defaultGradeScale(), 'parts' => AcrForm::defaultParts(), 'approver_labels' => AcrForm::defaultApprovers()],
            'total' => AcrForm::TOTAL,
            'can' => ['edit' => $request->user()->canAny(MasterDataRegistry::allowing(self::PERMISSION, 'edit'))],
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $template = AcrTemplate::query()->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'grade_scale' => ['bail', 'required', 'array', 'min:2', 'max:10'],
            'grade_scale.*.letter' => ['required', 'string', 'max:3', 'distinct:ignore_case'],
            'grade_scale.*.label' => ['required', 'string', 'max:50'],
            'grade_scale.*.points' => ['required', 'numeric', 'min:0', 'max:100'],
            'parts' => ['bail', 'required', 'array', 'min:1', 'max:10'],
            'parts.*.title' => ['required', 'string', 'max:100'],
            'parts.*.notes_label' => ['nullable', 'string', 'max:100'],
            'parts.*.items' => ['required', 'array', 'min:1', 'max:40'],
            'parts.*.items.*.label' => ['required', 'string', 'max:255'],
            'parts.*.items.*.kind' => ['required', Rule::in(AcrForm::KINDS)],
            'parts.*.items.*.max' => ['nullable', 'numeric'],
            'parts.*.items.*.min' => ['nullable', 'numeric'],
            'parts.*.items.*.direction' => ['nullable', 'string'],
            'parts.*.items.*.unit' => ['nullable', 'string', 'max:20'],
            'recommender_label' => ['required', 'string', 'max:60'],
            'approver_labels' => ['nullable', 'array', 'max:6'],
            'approver_labels.*' => ['nullable', 'string', 'max:60'],
        ], [
            'grade_scale.min' => 'A grade scale needs at least two grades.',
            'grade_scale.*.letter.distinct' => 'Each grade needs its own letter.',
            'parts.*.items.required' => 'A part needs at least one item.',
            'parts.*.items.min' => 'A part needs at least one item.',
        ], [
            'grade_scale.*.letter' => 'letter',
            'grade_scale.*.label' => 'grade name',
            'grade_scale.*.points' => 'points',
            'parts.*.title' => 'part title',
            'parts.*.notes_label' => 'notes box title',
            'parts.*.items.*.label' => 'item',
            'parts.*.items.*.kind' => 'how it is scored',
            'parts.*.items.*.unit' => 'unit',
            'recommender_label' => 'recommended by',
            'approver_labels.*' => 'signature line',
        ]);

        // What each kind of item needs, and the total of 100.
        $validator->after(function ($validator) use ($request) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $scale = (array) $request->input('grade_scale');
            if (max(array_map(fn ($g) => (float) $g['points'], $scale)) <= 0) {
                $validator->errors()->add('grade_scale', 'The top grade must be worth more than 0 points.');

                return;
            }

            foreach ((array) $request->input('parts') as $p => $part) {
                foreach ((array) $part['items'] as $i => $item) {
                    $at = "parts.{$p}.items.{$i}";
                    if ($item['kind'] === 'grade') {
                        continue;
                    }
                    $max = $item['max'] ?? null;
                    if (! is_numeric($max) || (float) $max <= 0 || (float) $max > 100) {
                        $validator->errors()->add("{$at}.max", 'The most points must be more than 0 and at most 100.');
                    }
                    if ($item['kind'] === 'ratio' && ! in_array($item['direction'] ?? null, AcrForm::DIRECTIONS, true)) {
                        $validator->errors()->add("{$at}.direction", 'Choose whether more or less is better.');
                    }
                    if ($item['kind'] === 'points') {
                        $min = $item['min'] ?? 0;
                        if (! is_numeric($min) || (float) $min < -100) {
                            $validator->errors()->add("{$at}.min", 'The fewest points must be a number, -100 at the lowest.');
                        } elseif (is_numeric($max) && (float) $min >= (float) $max) {
                            $validator->errors()->add("{$at}.min", 'The fewest points must be below the most points.');
                        }
                    }
                }
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $total = AcrForm::totalMax(AcrForm::normalizeParts((array) $request->input('parts')), AcrForm::normalizeGradeScale($scale));
            if (abs($total - AcrForm::TOTAL) > 0.001) {
                $validator->errors()->add('parts', 'The parts must add up to '.AcrForm::TOTAL.' points (now '.rtrim(rtrim(number_format($total, 2, '.', ''), '0'), '.').'), so the final grade bands fit.');
            }
        });

        $validator->validate();

        $template->update([
            'grade_scale' => AcrForm::normalizeGradeScale((array) $request->input('grade_scale')),
            'parts' => AcrForm::normalizeParts((array) $request->input('parts')),
            'recommender_label' => trim((string) $request->input('recommender_label')),
            'approver_labels' => AcrForm::normalizeApprovers((array) $request->input('approver_labels', [])),
        ]);

        return redirect()->route('acr-templates.design', $template->id)->with('success', 'The form of "'.$template->name.'" is saved. ACRs started from now on use it.');
    }
}
