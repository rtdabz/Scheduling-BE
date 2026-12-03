<?php

namespace App\Models\Concerns;

use App\Models\User;
use App\Support\ArchiveAuditRecorder;
use Illuminate\Database\Eloquent\SoftDeletes;

trait RecordsArchive
{
    use SoftDeletes {
        runSoftDelete as private runLaravelSoftDelete;
        restore as private restoreLaravelRecord;
    }

    public function initializeRecordsArchive(): void
    {
        $this->makeHidden('archive_audit_log_id');
    }

    public static function bootRecordsArchive(): void
    {
        static::softDeleted(static function (self $record): void {
            if (! ($record instanceof User)) {
                $record->linkArchiveAudit((int) ArchiveAuditRecorder::record($record)->id);
            }
        });
    }

    protected function runSoftDelete()
    {
        $this->getConnection()->transaction(function (): void {
            $this->linkArchiveAudit(null);
            $this->runLaravelSoftDelete();
        });
    }

    public function linkArchiveAudit(?int $id): void
    {
        if ($id !== null || $this->archive_audit_log_id !== null) {
            $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->update(['archive_audit_log_id' => $id]);
        }
        $this->setAttribute('archive_audit_log_id', $id);
        $this->syncOriginalAttribute('archive_audit_log_id');
    }

    public function restore()
    {
        $this->archive_audit_log_id = null;

        return $this->restoreLaravelRecord();
    }
}
