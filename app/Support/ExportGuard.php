<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Satu tempat untuk pembatasan hak dan pencatatan setiap export data. */
class ExportGuard
{
    public static function authorizeAndLog(Request $request, string $type): void
    {
        abort_unless($request->user()->canExport(), 403);
        ActivityLogger::log('data.exported', 'export', null, ['type' => $type], $request->user());
    }
}
