<?php

function hashes($tables, $exclude = null)
{
    $out = [];
    foreach ($tables as $table) {
        $query = DB::table($table)->orderBy('id');
        if ($exclude !== null) {
            $excludedIds = (array) $exclude;
            if ($table === 'activity_log') {
                $query->whereNotIn(DB::raw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(properties, '$.company_id')), '')"), array_map('strval', $excludedIds))
                    ->where(fn ($q) => $q->whereNotIn('causer_id', DB::table('users')->whereIn('company_id', $excludedIds)->select('id'))->orWhereNull('causer_id'));
            } else {
                $query->where(fn ($q) => $q->whereNotIn('company_id', $excludedIds)->orWhereNull('company_id'));
            }
        }
        $out[$table] = hash('sha256', $query->get()->toJson());
    }

    return $out;
}
