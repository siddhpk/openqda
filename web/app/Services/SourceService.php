<?php

namespace App\Services;

use App\Models\Note;
use App\Models\Source;
use App\Models\Variable;
use App\Support\StoragePaths;
use Illuminate\Support\Facades\File;

class SourceService
{
    public function destroySource($id): bool
    {

        try {

            // Find the document
            $source = Source::findOrFail($id);

            // Delete the original and the converted file, only inside the projects' storage folder
            foreach ([$source->upload_path, $source->converted?->path] as $path) {
                if ($real = StoragePaths::within($path)) {
                    File::delete($real);
                }
            }

            $source->sourceStatuses()->delete();
            // Delete all variables associated with the source
            Variable::where('source_id', $source->id)->delete();

            // Delete all notes associated with the source
            Note::where('target', $source->id)->delete();

            // Delete the database record
            $source->forceDelete();

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
}
