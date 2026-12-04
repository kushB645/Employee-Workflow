<?php

namespace App\Services\Employees;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class EmployeeDocumentValidator
{
    /** @return array{extension: string, mime: string, bytes: int, hash: string} */
    public function inspect(UploadedFile $file): array
    {
        $name = $file->getClientOriginalName();
        $bytes = $file->getSize();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = $file->getMimeType();
        $allowed = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
        if (! $file->isValid() || ! is_int($bytes) || $bytes < 1
            || $bytes > config('employee-documents.max_bytes')
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9 _-]{0,160}\.(pdf|png|jpe?g)$/iD', $name) !== 1
            || ! isset($allowed[$extension]) || $mime !== $allowed[$extension]) {
            $this->reject();
        }

        $content = file_get_contents($file->getRealPath());
        if ($content === false) {
            $this->reject();
        }
        if ($extension === 'pdf') {
            if (! str_starts_with($content, '%PDF-')
                || preg_match('/%%EOF\s*$/D', $content) !== 1
                || preg_match('/\/(JavaScript|JS|Launch|EmbeddedFile|OpenAction|AA|RichMedia|XFA|Encrypt)\b/i', $content)) {
                $this->reject();
            }
        } else {
            $image = @getimagesizefromstring($content);
            if (! $image || $image['mime'] !== $mime || $image[0] > 10000 || $image[1] > 10000
                || $image[0] * $image[1] > 25000000
                || ($mime === 'image/png' && (! str_starts_with($content, "\x89PNG\r\n\x1a\n") || ! str_ends_with($content, "\x00\x00\x00\x00IEND\xaeB\x60\x82")))
                || ($mime === 'image/jpeg' && (! str_starts_with($content, "\xff\xd8\xff") || ! str_ends_with($content, "\xff\xd9")))) {
                $this->reject();
            }
        }
        if (preg_match('/<\?(php|=)|<script|MZ.{0,128}PE\x00\x00/is', $content)) {
            $this->reject();
        }

        return ['extension' => $extension, 'mime' => $mime, 'bytes' => $bytes, 'hash' => hash('sha256', $content)];
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['file' => 'Upload a valid PDF, PNG or JPEG document within the allowed size.']);
    }
}
