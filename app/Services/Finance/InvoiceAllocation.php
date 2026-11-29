<?php

namespace App\Services\Finance;

use App\Models\Invoice;
use App\Models\Ticket;
use App\Models\Workshop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceAllocation
{
    /** Remove draft planning links inside the caller's locked deletion transaction. */
    public function removeDraft(Invoice $invoice): void
    {
        $ids = DB::table('finance_budget_invoices')->where('invoice_id', $invoice->id)->pluck('budget_id');
        DB::table('finance_budget_invoices')->where('invoice_id', $invoice->id)->delete();
        foreach ($ids as $id) {
            $budget = DB::table('finance_budgets')->where('id', $id)->lockForUpdate()->first();
            if (! $budget || $budget->workshop_id !== null
                || DB::table('finance_budget_invoices')->where('budget_id', $id)->exists()
                || DB::table('finance_expense_splits')->where('budget_id', $id)->exists()
                || DB::table('finance_fund_transfers')->where('budget_id', $id)->exists()) {
                continue;
            }
            // Delete only unused standalone plans; retain shared plans and financial history.
            DB::table('finance_budgets')->where('id', $id)->delete();
        }
    }

    /** Save inside the caller's finance-settings transaction lock. */
    public function saveManual(Invoice $invoice, array $context, array $targets, string $userId): void
    {
        $planner = app(FinancePlanner::class);
        $budget = $context['budget'];
        if ($budget) {
            DB::table('finance_budget_revisions')->insert(['budget_id' => $budget->id, 'before' => json_encode(['assumptions' => $planner->decode($budget->assumptions), 'targets' => $context['targets']]), 'after' => json_encode(['assumptions' => $context['assumptions'], 'targets' => $targets, 'changed_by' => $userId]), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('finance_budgets')->where('id', $budget->id)->update(['targets' => json_encode($targets), 'assumptions' => json_encode($context['assumptions']), 'manual' => true, 'updated_at' => now()]);
        } else {
            $row = ['workshop_id' => $context['workshopId'], 'name' => $context['workshop']->title ?? 'Invoice '.$invoice->invoice_number, 'date' => $context['date'], 'invoice_ids' => $context['ids'], 'assumptions' => $context['assumptions'], 'version_id' => $context['version']->id, 'targets' => $targets, 'warning' => null, 'manual' => true];
            $planner->apply(['token' => (string) Str::uuid(), 'rows' => [$row]], $userId, [0]);
        }
    }

    public function context(Invoice $invoice, ?int $versionId = null, ?array $supplied = null, ?Workshop $workshop = null): array
    {
        $planner = app(FinancePlanner::class);
        $parts = app(InvoiceAllocationParts::class);
        $budget = $workshop
            ? DB::table('finance_budgets')->where('workshop_id', $workshop->id)->first()
            : DB::table('finance_budgets')->whereNull('workshop_id')->whereIn('id', DB::table('finance_budget_invoices')->where('invoice_id', $invoice->id)->select('budget_id'))->first();
        $workshopId = $workshop?->id;
        $ids = $workshop ? app(WorkshopFunding::class)->invoiceIds($workshop->id) : [$invoice->id];
        $warning = ! $workshop && $parts->total($invoice) <= 0 && ($invoice->tickets()->exists() || $invoice->lines->contains(fn ($line) => app(WorkshopFunding::class)->entries($line)->isNotEmpty())) ? 'Allocation managed by workshop.' : null;
        $date = $invoice->issue_date?->toDateString() ?? today()->toDateString();
        if ($workshop) {
            $date = $workshop->starts_at->toDateString();
        }
        $version = PricingVersion::forDate($date, $budget ? (int) $budget->pricing_version_id : ($versionId ?? $workshop?->pricing_version_id));
        $assumptions = $budget ? $planner->decode($budget->assumptions) : ['tax_rate' => GstRate::forLine($invoice->lines->first() ?? [], $invoice->exists ? GstRate::LEGACY : GstRate::current()), 'participants' => $workshop ? Ticket::where('workshop_id', $workshopId)->whereIn('status', [Ticket::STATUS_PAID, Ticket::STATUS_PENDING_DOOR, Ticket::STATUS_PENDING_XFER, Ticket::STATUS_ACCOUNT])->count() : 0, 'hours' => $workshop ? $workshop->teachingHours() : 0, 'travel_minutes' => 0, 'venue_supplied' => false];
        if ($supplied !== null && $workshop) {
            $assumptions['supplied_categories'] = $supplied;
        }
        $rules = $planner->decode($version->rules);
        $suggestedTargets = [];
        $automaticWarning = null;
        if ($workshop) {
            $assumptions['pricing_participants'] ??= min($workshop->max_tickets ?: PHP_INT_MAX, (int) ($planner->decode($version->prices)['pricing_participants'] ?? 10));
            $assumptions = array_merge($assumptions, ['participants' => Ticket::where('workshop_id', $workshopId)->whereIn('status', Ticket::activePurchasedStatuses())->count(), 'hours' => $workshop->teachingHours(), 'venue_supplied' => (bool) ($assumptions['venue_supplied'] ?? false)]);
            $savedSupplied = $budget ? ($assumptions['supplied_categories'] ?? null) : null;
            $assumptions = array_replace($assumptions, app(WorkshopFunding::class)->assumptions($workshop));
            if ($savedSupplied !== null) $assumptions['supplied_categories'] = $savedSupplied;
            if ($supplied !== null) $assumptions['supplied_categories'] = $supplied;
            $suggestedTargets = $planner->targets($rules, $assumptions);
        } else {
            $assumptions = ['source' => 'invoice_lines', 'lines' => []];
            foreach (WorkshopLine::allocationLines($invoice->lines()->get()->filter(fn ($line) => $parts->lineKey($line, $invoice->loadMissing('tickets')) === 'invoice')->toArray()) as $lineData) {
                // Linked workshop delivery charges are budgeted on the workshop. Travel
                // rows remain invoice-owned even when linked to a workshop for defaults.
                if (($lineData['kind'] ?? null) === 'workshop' && ! empty($lineData['details_json']['workshop']['linked_workshop_id'])) continue;
                $line = (object) $lineData;
                if ($line->kind === 'workshop') {
                    $details = $line->details_json['workshop'] ?? null;
                    if (! is_array($details) || empty($details['hours']) || empty($details['seats'])) {
                        $automaticWarning = 'Add hours and seats to each workshop line before applying pricing defaults. Existing combined lines need an explicit breakdown.';

                        continue;
                    }
                    $inputs = ['participants' => (int) $details['seats'], 'hours' => (float) $details['hours'], 'venue_supplied' => (bool) ($details['venue_supplied'] ?? true), 'travel_minutes' => 0, 'supplied_categories' => $details['supplied_categories'] ?? [], 'tax_rate' => (float) $line->tax_rate, 'gst_applicable' => (float) $line->tax_rate > 0];
                    if (isset($line->details_json['pricing_basis']['participants'])) {
                        $inputs['pricing_participants'] = max(1, min(10000, (int) $line->details_json['pricing_basis']['participants']));
                    }
                    $assumptions['lines'][] = ['line_number' => $line->line_number] + $inputs;
                    foreach ($planner->targets(array_filter($rules, fn ($rule) => $rule['basis'] !== 'travel'), $inputs) as $id => $amount) {
                        $suggestedTargets[$id] = ($suggestedTargets[$id] ?? 0) + $amount;
                    }
                } elseif ($line->kind === 'travel') {
                    $units = $line->details_json['travel']['billable_units'] ?? null;
                    if ($units === null) {
                        $automaticWarning = 'Set the billable 15-minute units on travel lines before applying pricing defaults.';

                        continue;
                    }
                    $assumptions['lines'][] = ['kind' => 'travel', 'units' => (int) $units, 'tax_rate' => (float) $line->tax_rate, 'gst_applicable' => (float) $line->tax_rate > 0, 'supplied_categories' => $line->details_json['travel']['supplied_categories'] ?? []];
                    foreach ($rules as $rule) {
                        if ($rule['basis'] === 'travel') {
                            $id = $rule['category_id'];
                            $suggestedTargets[$id] = ($suggestedTargets[$id] ?? 0) + (int) round((! empty($rule['suppliable']) && ($line->details_json['travel']['supplied_categories'][$id] ?? false) ? 0 : $units) * $rule['rate_cents']);
                        }
                    }
                }
            }
        }
        if (! $workshop) {
            $assumptions['product_lines'] = app(ProductAllocation::class)->lines($invoice);
            foreach ($assumptions['product_lines'] as $productLine) {
                foreach ($productLine['targets'] as $id => $amount) {
                    $suggestedTargets[$id] = ($suggestedTargets[$id] ?? 0) + $amount;
                }
            }
        }
        $targets = $budget ? $planner->decode($budget->targets) : $suggestedTargets;

        $income = $parts->income($ids, $workshopId);
        $rounding = ($budget->manual ?? false) ? [] : $planner->rounding($version, $assumptions);
        if (! empty($rounding['product_lines'])) {
            $rounding['received_lines'] = app(ProductAllocation::class)->balances($parts->events($ids, $workshopId));
        }
        $funding = $planner->funding($targets, $income['net'], $rounding);
        $total = Invoice::with(['lines', 'tickets'])->whereIn('id', $ids)->get()->sum(fn ($item) => $parts->total($item, $workshopId));

        $editorTargets = $targets;
        $roundingAmount = min(max(0, $total - array_sum($targets)), (int) ($rounding['limit'] ?? 0));
        if (! empty($rounding['category_id']) && $roundingAmount > 0) {
            $id = $rounding['category_id'];
            $editorTargets[$id] = ($editorTargets[$id] ?? 0) + $roundingAmount;
        }
        $categories = DB::table('finance_categories')->whereIn('kind', ['cost', 'owner'])->where(fn ($query) => $query->where('active', true)->orWhereIn('id', array_keys($editorTargets)))->orderBy('priority')->get();

        return compact('budget', 'categories', 'targets', 'income', 'funding', 'total', 'ids', 'workshopId', 'workshop', 'version', 'assumptions', 'date', 'warning', 'suggestedTargets', 'automaticWarning', 'editorTargets', 'roundingAmount');
    }

    public function sync(Invoice $invoice, ?string $userId, bool $force = false, ?int $versionId = null, ?array $supplied = null): void
    {
        DB::transaction(function () use ($invoice, $userId, $force, $versionId, $supplied): void {
            DB::table('finance_settings')->where('id', 1)->lockForUpdate()->first();
            $context = $this->context($invoice, $versionId, $supplied);
            $budget = $context['budget'];
            $userId ??= $context['version']->created_by;
            if (! $userId) {
                $author = $invoice->lines->pluck('product_allocation_snapshot.updated_by')->filter()->first();
                $userId = $author ? \App\Models\User::whereKey($author)->value('id') : null;
            }
            if (! $userId) {
                return;
            }
            if (($context['warning'] && ! $budget) || $context['automaticWarning'] || (! $context['suggestedTargets'] && ! $budget) || ($budget && $budget->manual && ! $force)) {
                return;
            }
            $planner = app(FinancePlanner::class);
            if ($budget) {
                if ($planner->decode($budget->targets) !== $context['suggestedTargets'] || $planner->decode($budget->assumptions) !== $context['assumptions'] || $budget->manual) {
                    DB::table('finance_budget_revisions')->insert(['budget_id' => $budget->id, 'before' => json_encode(['assumptions' => $planner->decode($budget->assumptions), 'targets' => $planner->decode($budget->targets)]), 'after' => json_encode(['assumptions' => $context['assumptions'], 'targets' => $context['suggestedTargets'], 'changed_by' => $userId]), 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('finance_budgets')->where('id', $budget->id)->update(['targets' => json_encode($context['suggestedTargets']), 'assumptions' => json_encode($context['assumptions']), 'manual' => false, 'updated_at' => now()]);
                }
            } else {
                $row = ['workshop_id' => $context['workshopId'], 'name' => $context['workshop']->title ?? 'Invoice '.$invoice->invoice_number, 'date' => $context['date'], 'invoice_ids' => $context['ids'], 'assumptions' => $context['assumptions'], 'version_id' => $context['version']->id, 'targets' => $context['suggestedTargets'], 'warning' => null, 'manual' => false];
                $planner->apply(['token' => (string) Str::uuid(), 'rows' => [$row]], $userId, [0]);
            }
        });
    }
}
