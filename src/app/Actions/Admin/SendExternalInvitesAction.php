<?php

namespace App\Actions\Admin;

use App\Enums\ProcedureStatus;
use App\Exceptions\DomainException;
use App\Jobs\SendExternalInvitesJob;
use App\Models\ExternalInviteBatch;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Массовая рассылка приглашений на email незарегистрированным участникам (фаза 6.8).
 */
class SendExternalInvitesAction
{
    /**
     * Создаёт batch и ставит Job на отправку писем.
     *
     * @param Procedure $procedure Целевая ТЗП
     * @param list<string> $emails Список email
     * @param list<UploadedFile> $attachments Файлы для прикрепления к письму
     * @param User $initiator Администратор
     * @return ExternalInviteBatch
     *
     * @throws DomainException
     */
    public function execute(Procedure $procedure, array $emails, array $attachments, User $initiator): ExternalInviteBatch
    {
        if (! in_array($procedure->status, [
            ProcedureStatus::Accepting,
            ProcedureStatus::AuctionPending,
        ], true)) {
            throw new DomainException(
                message: 'Приглашения можно отправлять только по опубликованной процедуре.',
                statusCode: 422,
            );
        }

        $normalized = $this->normalizeEmails($emails);

        if ($normalized === []) {
            throw new DomainException(
                message: 'Укажите хотя бы один корректный email.',
                statusCode: 422,
            );
        }

        $this->assertAttachmentsSize($attachments);

        [$toSend, $skipped] = $this->deduplicate($procedure, $normalized);

        if ($toSend === []) {
            throw new DomainException(
                message: 'Все указанные email уже приглашены или зарегистрированы как участники.',
                statusCode: 422,
            );
        }

        $batchId = null;

        try {
            return DB::transaction(function () use ($procedure, $toSend, $skipped, $attachments, $initiator, &$batchId): ExternalInviteBatch {
                $batch = ExternalInviteBatch::query()->create([
                    'procedure_id' => $procedure->id,
                    'emails' => $toSend,
                    'duplicates_skipped' => $skipped !== [] ? $skipped : null,
                    'created_by' => $initiator->id,
                    'sent_at' => null,
                ]);
                $batchId = $batch->id;

                $batch->update([
                    'attachments' => $this->storeAttachments($attachments, $batch->id),
                ]);

                SendExternalInvitesJob::dispatch($batch->id)->afterCommit();

                activity('procedure')
                    ->causedBy($initiator)
                    ->performedOn($procedure)
                    ->event('external_invites_sent')
                    ->withProperties([
                        'batch_id' => $batch->id,
                        'count' => count($toSend),
                        'skipped' => count($skipped),
                        'attachments' => count($attachments),
                    ])
                    ->log('Запущена рассылка внешних приглашений');

                return $batch;
            });
        } catch (Throwable $exception) {
            if ($batchId !== null) {
                Storage::disk('local')->deleteDirectory("external_invite_attachments/{$batchId}");
            }

            throw $exception;
        }
    }

    /**
     * Проверяет суммарный размер файлов перед сохранением.
     *
     * @param list<UploadedFile> $attachments
     * @return void
     *
     * @throws DomainException
     */
    private function assertAttachmentsSize(array $attachments): void
    {
        $totalSize = array_sum(array_map(
            fn (UploadedFile $attachment): int => $attachment->getSize() ?: 0,
            $attachments,
        ));

        if ($totalSize > 15 * 1024 * 1024) {
            throw new DomainException(
                message: 'Общий размер вложений не должен превышать 15 МБ.',
                statusCode: 422,
            );
        }
    }

    /**
     * Сохраняет вложения в закрытом хранилище и возвращает их снимок для очереди.
     *
     * @param list<UploadedFile> $attachments
     * @return list<array{path: string, name: string, mime: string, size: int}>
     */
    private function storeAttachments(array $attachments, int $batchId): array
    {
        return array_map(function (UploadedFile $attachment) use ($batchId): array {
            $path = $attachment->store("external_invite_attachments/{$batchId}", 'local');

            return [
                'path' => $path,
                'name' => str_replace(["\r", "\n"], '', $attachment->getClientOriginalName()),
                'mime' => $attachment->getMimeType() ?: 'application/octet-stream',
                'size' => $attachment->getSize() ?: 0,
            ];
        }, $attachments);
    }

    /**
     * @param list<string> $emails Сырые email
     * @return list<string>
     */
    private function normalizeEmails(array $emails): array
    {
        $result = [];

        foreach ($emails as $email) {
            $normalized = mb_strtolower(trim((string) $email));

            if ($normalized !== '' && filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
                $result[] = $normalized;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @param Procedure $procedure ТЗП
     * @param list<string> $emails Нормализованные email
     * @return array{0: list<string>, 1: list<string>}
     */
    private function deduplicate(Procedure $procedure, array $emails): array
    {
        $participantEmails = $procedure->participants()
            ->with('user:id,email')
            ->get()
            ->pluck('user.email')
            ->filter()
            ->map(fn (string $e) => mb_strtolower($e))
            ->all();

        $previousBatchEmails = ExternalInviteBatch::query()
            ->where('procedure_id', $procedure->id)
            ->pluck('emails')
            ->flatten()
            ->map(fn ($e) => mb_strtolower((string) $e))
            ->all();

        $known = array_unique(array_merge($participantEmails, $previousBatchEmails));

        $toSend = [];
        $skipped = [];

        foreach ($emails as $email) {
            if (in_array($email, $known, true)) {
                $skipped[] = $email;
            } else {
                $toSend[] = $email;
                $known[] = $email;
            }
        }

        return [$toSend, $skipped];
    }
}
