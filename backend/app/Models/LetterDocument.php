<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class LetterDocument extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'letter_documents';

    protected $fillable = ['letter_request_id', 'template_id', 'template_code', 'template_name', 'docx_path', 'pdf_path', 'generated_at', 'generated_by', 'version', 'status', 'generation_id'];

    protected $hidden = ['docx_path', 'pdf_path'];

    protected $casts = ['generated_at' => 'datetime', 'version' => 'integer'];
}
