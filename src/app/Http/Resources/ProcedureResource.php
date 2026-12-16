<?php

namespace App\Http\Resources;

use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Models\Procedure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Админский ресурс ТЗП (торгово-закупочной процедуры) ЭТП.
 *
 * В отличие от публичного — отдаёт контакты заказчика и служебные поля.
 *
 * @mixin Procedure
 */
class ProcedureResource extends JsonResource
{
    /**
     * Преобразует процедуру в JSON для админки.
     *
     * @param  Request  $request  Текущий HTTP-запрос
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'title' => $this->title,
            'description' => $this->description,
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'trade_direction' => $this->trade_direction?->value,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            // Фаза торгов: пауза не отражена в status (там остаётся in_progress)
            'auction_trade_status' => $this->auctionTradeStatus()?->value,
            'auction_trade_status_label' => $this->auctionTradeStatusLabel(),
            'auction_is_paused' => $this->type === ProcedureType::Auction
                ? (bool) $this->auctionSetting?->is_paused
                : null,
            'visibility' => $this->visibility?->value,
            'company_id' => $this->company_id,
            'company' => $this->whenLoaded('company', function () {
                return [
                    'id' => $this->company->id,
                    'name' => $this->company->name,
                ];
            }),
            'classifier_category_id' => $this->classifier_category_id,
            'classifier_category' => $this->whenLoaded('category', function () {
                return [
                    'id' => $this->category->id,
                    'name' => $this->category->name,
                ];
            }),
            'responsible_user_id' => $this->responsible_user_id,
            'responsible_user' => $this->whenLoaded('responsibleUser', function () {
                return [
                    'id' => $this->responsibleUser->id,
                    'inn' => $this->responsibleUser->inn,
                    'email' => $this->responsibleUser->email,
                ];
            }),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', function () {
                return [
                    'id' => $this->creator->id,
                    'inn' => $this->creator->inn,
                    'email' => $this->creator->email,
                ];
            }),
            'customer_contact_name' => $this->customer_contact_name,
            'customer_contact_phone' => $this->when(
                $request->user()?->hasAnyRole(['super_admin', 'trade_admin']),
                $this->customer_contact_phone,
            ),
            'customer_contact_email' => $this->customer_contact_email,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'manual_closed_at' => $this->manual_closed_at?->toIso8601String(),
            'manual_closed_by' => $this->manual_closed_by,
            'capabilities' => [
                'can_edit_core' => $request->user()?->hasAnyRole(['super_admin', 'trade_admin'])
                    && ! $this->isManuallyClosed(),
                'can_manually_close' => $request->user()?->hasAnyRole(['super_admin', 'trade_admin'])
                    && ! $this->isManuallyClosed()
                    && ! ($this->type === ProcedureType::Auction && (
                        $this->status === ProcedureStatus::Completed
                        || ($this->ends_at !== null && $this->ends_at->lte(now()))
                    )),
                'can_manage_documents' => $request->user()?->hasAnyRole(['super_admin', 'trade_admin'])
                    && ! $this->isManuallyClosed(),
            ],
            'results_published' => $this->results_published,
            'storage_years' => $this->storage_years,
            'source_procedure_id' => $this->source_procedure_id,
            'source_procedure' => $this->whenLoaded('sourceProcedure', function () {
                if ($this->sourceProcedure === null) {
                    return null;
                }

                return [
                    'id' => $this->sourceProcedure->id,
                    'number' => $this->sourceProcedure->number,
                    'title' => $this->sourceProcedure->title,
                ];
            }),
            'created_auctions' => $this->whenLoaded('childProcedures', function () {
                return $this->childProcedures
                    ->filter(fn ($procedure) => $procedure->type === ProcedureType::Auction)
                    ->map(fn ($procedure) => [
                        'id' => $procedure->id,
                        'number' => $procedure->number,
                        'title' => $procedure->title,
                        'status' => $procedure->status?->value,
                        'status_label' => $procedure->status?->label(),
                    ])
                    ->values();
            }),
            'auction_setting' => $this->whenLoaded('auctionSetting', function () {
                if ($this->auctionSetting === null) {
                    return null;
                }

                return (new AuctionSettingResource($this->auctionSetting))->resolve();
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
