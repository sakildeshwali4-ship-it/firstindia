<?php

namespace App\Exports;

use App\Models\Video;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class ExportVideoViews implements FromCollection, WithHeadings
{
    /**
    * @return \Illuminate\Support\Collection
    */
    public function collection()
    {
        return Video::select('id', 'name', 'view')->get();
    }
	
	public function headings(): array
    {
        return [
          'Video Id','Video Title','Views'
        ];
    }
}
