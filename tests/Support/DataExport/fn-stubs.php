<?php

declare(strict_types=1);

/**
 * Stand-ins for the model wrappers `php stone generate model` writes for the data-export job functions, so the
 * generated worker can run in a unit test. Each one calls Database::fn() with the function's real name, exactly
 * like the generated wrappers do, so a test sees every database call the worker makes.
 */

namespace App\Database\Functions;

use StoneScriptPHP\Database;

/** @param list<array<string,mixed>> $rows */
function dataExportStubModels(array $rows, string $class): array
{
    $out = [];
    foreach ($rows as $row) {
        $model = new $class();
        foreach ($row as $k => $v) {
            $model->$k = $v;
        }
        $out[] = $model;
    }
    return $out;
}

class ClaimExportJobParams
{
    public int $p_limit = 1;
}

class ClaimExportJobModel
{
    public string $job_uuid = '';
    public string $export_scope = '';
    public string $format = 'csv';
    public string $requested_by = '';
    public string $tenant_id = '';
}

class FnClaimExportJob
{
    public static function run(ClaimExportJobParams $p, \StoneScriptPHP\Auth\Actor $actor): array
    {
        return dataExportStubModels(Database::fn('claim_export_job', [$p->p_limit], $actor), ClaimExportJobModel::class);
    }
}

class CompleteExportJobParams
{
    public string $p_job_uuid = '';
    public string $p_artifact_ref = '';
    public string $p_expires_at = '';
}

class FnCompleteExportJob
{
    public static function run(CompleteExportJobParams $p, \StoneScriptPHP\Auth\Actor $actor): array
    {
        return Database::fn('complete_export_job', [$p->p_job_uuid, $p->p_artifact_ref, $p->p_expires_at], $actor);
    }
}

class FailExportJobParams
{
    public string $p_job_uuid = '';
    public string $p_error = '';
}

class FnFailExportJob
{
    public static function run(FailExportJobParams $p, \StoneScriptPHP\Auth\Actor $actor): array
    {
        return Database::fn('fail_export_job', [$p->p_job_uuid, $p->p_error], $actor);
    }
}

class ReapStaleExportJobsParams
{
    public string $p_stale_after = '';
}

class FnReapStaleExportJobs
{
    public static function run(ReapStaleExportJobsParams $p, \StoneScriptPHP\Auth\Actor $actor): array
    {
        return Database::fn('reap_stale_export_jobs', [$p->p_stale_after], $actor);
    }
}

class ExpireSucceededExportJobsModel
{
    public string $artifact_ref = '';
}

class FnExpireSucceededExportJobs
{
    public static function run(\StoneScriptPHP\Auth\Actor $actor): array
    {
        return dataExportStubModels(Database::fn('expire_succeeded_export_jobs', [], $actor), ExpireSucceededExportJobsModel::class);
    }
}
