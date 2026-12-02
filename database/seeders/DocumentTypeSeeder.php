<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use Illuminate\Database\Seeder;

class DocumentTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            DocumentType::REPORT => 'REPORT',
            DocumentType::POLICY_DRAFT => 'POLICY',
            DocumentType::FINANCIAL_RECORD => 'FINANCIAL',
            DocumentType::PROJECT_PROPOSAL => 'PROPOSAL',
            DocumentType::MEMO => 'MEMO',
            DocumentType::OTHER => 'OTHER',
        ];

        foreach ($types as $name => $code) {
            DocumentType::firstOrCreate(['name' => $name], [
                'reference_code' => $code,
                // "Other" never gets AI feedback.
                'ai_feedback_enabled' => $name !== DocumentType::OTHER,
            ]);
        }
    }
}
