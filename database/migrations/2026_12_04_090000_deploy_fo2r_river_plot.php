<?php

use App\Enums\AnalysisCategory;
use App\Enums\ControlledFormCategory;
use App\Enums\ControlledFormRevisionStatus;
use App\Models\AnalysisCategory as AnalysisCategoryModel;
use App\Models\AnalysisType;
use App\Models\ControlledForm;
use App\Models\ControlledFormRevision;
use App\Models\User;
use App\Services\ControlledFormService;
use App\Services\RevisionWorkflow;
use App\Support\OfficialAnalysisCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Http\UploadedFile;

/**
 * Deploy only the LSP-7.8-FO2R (River Water) result form to an existing server.
 *
 * Touches ONLY the FO2R form, its revision, its PDF, its fields, and its panel
 * bindings. It does NOT re-import any other controlled form, does NOT delete
 * other revisions, and does NOT run DatabaseSeeder or ControlledFormDefaultsSeeder.
 *
 * Source of truth: config/result_ww_physico_river_form_fields.php
 * Run on the server with:
 *   php artisan migrate --path=database/migrations/2026_12_04_090000_deploy_fo2r_river_plot.php --force
 */
return new class extends Migration
{
    private const FORM_CODE = 'LSP-7.8-FO2R';

    private const PDF = 'PC Wastewater result Form Issue 18 09012026 blank no-pab.pdf';

    public function up(): void
    {
        $admin = User::query()->where('email', 'admin@nppc.local')->first()
            ?? User::query()->orderBy('id')->first();
        if (! $admin) {
            return;
        }

        $this->ensureWw15();

        $meta = OfficialAnalysisCatalog::resultFormRegistry()['ww_physico_river'] ?? null;
        if (! is_array($meta)) {
            return;
        }

        $forms = app(ControlledFormService::class);
        $workflow = app(RevisionWorkflow::class);

        $form = ControlledForm::query()->firstOrCreate(
            ['form_code' => self::FORM_CODE],
            [
                'name' => $meta['name'],
                'description' => sprintf(
                    'Official %s · %s · Eff. %s. River Water physico sheet.',
                    $meta['official'],
                    $meta['revision'],
                    $meta['effective'],
                ),
                'department' => 'Laboratory',
                'category' => ControlledFormCategory::AnalysisResult,
                'analysis_package_id' => null,
                'analyst_signatory_slots' => 4,
                'analyst_require_prc' => true,
            ],
        );

        $form->fill([
            'name' => $meta['name'],
            'analysis_package_id' => null,
            'analyst_signatory_slots' => 4,
            'analyst_require_prc' => true,
        ])->save();

        $orderedIds = $this->panelTypeIds();
        if ($orderedIds !== []) {
            $forms->syncBindings($form, $orderedIds, null);
        }

        if (! $forms->hasBlueprint($form)) {
            return;
        }

        $revision = $form->activeRevision() ?? $form->revisions()->latest('id')->first();
        if (! $revision) {
            $revision = $form->revisions()->create([
                'revision' => '1',
                'status' => ControlledFormRevisionStatus::Draft,
                'created_by' => $admin->id,
                'fill_mode' => ControlledFormRevision::FILL_MODE_OVERLAY,
                'notes' => 'Deploy River Water FO2R Form Designer plot.',
            ]);
        } elseif (! $revision->status->isEditable() && $revision->status !== ControlledFormRevisionStatus::Active) {
            $revision = $form->revisions()->create([
                'revision' => (string) str_pad(
                    (string) max(1, ((int) $form->revisions()->max('revision')) + 1),
                    2,
                    '0',
                    STR_PAD_LEFT,
                ),
                'status' => ControlledFormRevisionStatus::Draft,
                'created_by' => $admin->id,
                'fill_mode' => ControlledFormRevision::FILL_MODE_OVERLAY,
                'notes' => 'Deploy River Water FO2R Form Designer plot.',
            ]);
        }

        $absolute = resource_path('forms/official/'.self::PDF);
        if (is_file($absolute) && $revision->status !== ControlledFormRevisionStatus::Active && ! $revision->hasCanonicalPdf()) {
            $upload = new UploadedFile($absolute, self::PDF, 'application/pdf', null, true);
            $revision = $forms->attachFile($form, $revision->fresh() ?? $revision, $upload);
        }

        $forms->importBlueprint($revision->fresh() ?? $revision);
        $revision = $revision->fresh() ?? $revision;
        $revision->touch();

        if (
            $revision->hasCanonicalPdf()
            && $revision->fields()->exists()
            && $revision->status !== ControlledFormRevisionStatus::Active
        ) {
            $workflow->activate($revision, $admin);
        }

        if ($revision->status === ControlledFormRevisionStatus::Active
            && (int) $form->fresh()->current_revision_id !== (int) $revision->id
        ) {
            $form->update(['current_revision_id' => $revision->id]);
        }
    }

    public function down(): void
    {
        // Leave the deployed FO2R form, PDF, and plot in place.
    }

    private function ensureWw15(): void
    {
        $category = AnalysisCategoryModel::query()->firstOrCreate(
            ['slug' => AnalysisCategory::WasteWater->value],
            [
                'name' => AnalysisCategory::WasteWater->label(),
                'sort_order' => 0,
                'is_active' => true,
            ],
        );

        // Create WW-15 only when missing. Never overwrite an existing row's price or name on the server.
        $method = OfficialAnalysisCatalog::methodForCode('WW-15');
        AnalysisType::query()->firstOrCreate(
            ['code' => 'WW-15'],
            [
                'name' => '*Nitrite (mg/L)',
                'method' => $method,
                'category_id' => $category->id,
                'default_price' => 750,
                'is_active' => true,
                'show_on_kiosk' => true,
                'catalog_scope' => OfficialAnalysisCatalog::scopeForDefinition(
                    AnalysisCategory::WasteWater->value,
                    ['WW-15', '*Nitrite (mg/L)', 750],
                )->value,
                'sort_order' => (int) (AnalysisType::query()->max('sort_order') ?? 0) + 1,
            ],
        );
    }

    /**
     * @return list<int>
     */
    private function panelTypeIds(): array
    {
        $codes = OfficialAnalysisCatalog::wastewaterPhysicoPanelTypeCodes();
        $byCode = AnalysisType::query()
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        return collect($codes)
            ->map(fn (string $code) => $byCode->get($code)?->id)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }
};
