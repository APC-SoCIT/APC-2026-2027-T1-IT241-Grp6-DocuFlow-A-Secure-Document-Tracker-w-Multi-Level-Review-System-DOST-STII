<?php

namespace App\Services;

use App\Models\Attachment;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * Checks submitted links with Google Drive: whether DocuFlow's Google account
 * can read the file, what kind of file it is, and a hash of its content.
 * A problem at Google never stops the page: the link is "Google unreachable".
 */
class GoogleDriveService
{
    public const WRONG_TYPE = 'Only PDF, Word (DOCX), and Excel (XLSX) files can be linked from Google Drive.';

    public const TOO_BIG = 'Files linked from Google Drive must be 10MB or smaller, like uploaded files.';

    private const SCOPE = 'https://www.googleapis.com/auth/drive.readonly';

    private const API = 'https://www.googleapis.com/drive/v3/files/';

    private const TIMEOUT = 10; // seconds per call

    private const TIME_FOR_ALL = 25; // seconds for all links of a submission

    private const TOKEN_MINUTES = 50;

    // Google's own files have no bytes to hash: the text they export to is hashed.
    private const EXPORTS = [
        'application/vnd.google-apps.document' => 'text/plain',
        'application/vnd.google-apps.spreadsheet' => 'text/csv', // the first sheet
        'application/vnd.google-apps.presentation' => 'text/plain',
    ];

    private const FILE_TYPES = [
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    // A 403 about DocuFlow's own quota or settings, not about the file's sharing.
    private const NOT_ABOUT_SHARING = [
        'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'dailyLimitExceededUnreg',
        'quotaExceeded', 'accessNotConfigured', 'insufficientPermissions',
    ];

    /**
     * The account submitters share their files with.
     */
    public function accountEmail(): string
    {
        return config('docuflow.google_account_email')
            ?: ($this->credentials()['client_email'] ?? 'docuflow@stii.dost.gov.ph');
    }

    /**
     * Check every link once. When Google can't be reached for one of them,
     * or it takes too long, the rest are not waited for.
     *
     * @param  array<int, string>  $urls
     * @return array<int, LinkCheck> With the same keys.
     */
    public function checkAll(array $urls): array
    {
        $deadline = microtime(true) + self::TIME_FOR_ALL;
        $reachable = true;
        $checks = [];

        foreach ($urls as $key => $url) {
            $checks[$key] = $reachable && microtime(true) < $deadline
                ? $this->check($url)
                : new LinkCheck(Attachment::CHECK_GOOGLE_UNREACHABLE);
            $reachable = $checks[$key]->result !== Attachment::CHECK_GOOGLE_UNREACHABLE;
        }

        return $checks;
    }

    public function check(string $url): LinkCheck
    {
        try {
            return $this->checkFile((string) Attachment::googleFileIdFrom($url));
        } catch (Throwable $e) {
            // Never Google's answer itself: it can name the file or its owner.
            Log::warning('Google Drive could not be reached: '.$e::class);

            return new LinkCheck(Attachment::CHECK_GOOGLE_UNREACHABLE);
        }
    }

    private function checkFile(string $id): LinkCheck
    {
        if ($this->credentials() === null) {
            return new LinkCheck(Attachment::CHECK_GOOGLE_UNREACHABLE);
        }

        $answer = $this->get($id, ['fields' => 'id,name,mimeType,size', 'supportsAllDrives' => 'true']);
        if ($answer->status() === 401) {
            Cache::forget($this->tokenKey());
        }
        if ($answer->notFound() || ($answer->forbidden() && ! in_array($this->reason($answer), self::NOT_ABOUT_SHARING, true))) {
            return new LinkCheck(Attachment::CHECK_NOT_SHARED);
        }
        if (! $answer->ok() || ! is_string($answer->json('mimeType'))) {
            Log::warning('Google Drive could not check a link: '.$answer->status().' '.$this->reason($answer));

            return new LinkCheck(Attachment::CHECK_GOOGLE_UNREACHABLE);
        }

        $type = $answer->json('mimeType');
        $name = mb_substr((string) $answer->json('name'), 0, 255) ?: null;
        $isExport = isset(self::EXPORTS[$type]);

        if (! $isExport && ! in_array($type, self::FILE_TYPES, true)) {
            return new LinkCheck(Attachment::CHECK_UNREADABLE, error: self::WRONG_TYPE);
        }
        if (! $isExport && (int) $answer->json('size') > AttachmentService::MAX_FILE_KB * 1024) {
            return new LinkCheck(Attachment::CHECK_UNREADABLE, error: self::TOO_BIG);
        }

        try {
            $content = $isExport
                ? $this->get("{$id}/export", ['mimeType' => self::EXPORTS[$type]])
                : $this->get($id, ['alt' => 'media', 'supportsAllDrives' => 'true']);
            $body = $content->ok() ? $content->body() : null;
        } catch (Throwable) {
            $body = null;
        }

        return $body === null
            ? new LinkCheck(Attachment::CHECK_UNREADABLE, mimeType: $type, fileName: $name)
            : new LinkCheck(Attachment::CHECK_CHECKED, $this->hash($body, $isExport), $type, $name);
    }

    /**
     * An export with no text (e.g. slides with only pictures) has no hash:
     * all of them would look the same.
     */
    private function hash(string $body, bool $isExport): ?string
    {
        if ($isExport) {
            $body = trim(str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $body)));
        }

        return $body === '' ? null : hash('sha256', $body);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function get(string $path, array $query): Response
    {
        return Http::withToken($this->token())
            ->connectTimeout(5)
            ->timeout(self::TIMEOUT)
            ->get(self::API.$path, $query);
    }

    private function reason(Response $answer): string
    {
        return (string) $answer->json('error.errors.0.reason');
    }

    private function token(): string
    {
        return Cache::remember($this->tokenKey(), now()->addMinutes(self::TOKEN_MINUTES), function () {
            $answer = (new ServiceAccountCredentials(self::SCOPE, $this->credentials()))->fetchAuthToken(
                fn (RequestInterface $request) => Http::connectTimeout(5)
                    ->timeout(self::TIMEOUT)
                    ->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type'))
                    ->send($request->getMethod(), (string) $request->getUri())
                    ->throw()
                    ->toPsrResponse(),
            );

            return $answer['access_token'] ?? throw new RuntimeException('Google gave no access token.');
        });
    }

    private function tokenKey(): string
    {
        return 'google_drive_token:'.hash('sha256', (string) config('docuflow.google_service_account_json'));
    }

    /**
     * The service account's key, or null when it isn't set up.
     *
     * @return array<string, string>|null
     */
    private function credentials(): ?array
    {
        $key = json_decode((string) base64_decode((string) config('docuflow.google_service_account_json'), true), true);

        return is_array($key) && filled($key['client_email'] ?? null) && filled($key['private_key'] ?? null) ? $key : null;
    }
}
