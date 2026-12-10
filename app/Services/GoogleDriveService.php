<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class GoogleDriveService
{
  private string $baseUrl = 'https://www.googleapis.com/drive/v3';

  public function token(): string
  {
    $response = Http::asForm()
      ->timeout(30)
      ->retry(3, 1000)
      ->post('https://oauth2.googleapis.com/token', [
        'client_id' => config('services.google.client_id'),
        'client_secret' => config('services.google.client_secret'),
        'refresh_token' => config('services.google.refresh_token'),
        'grant_type' => 'refresh_token',
      ]);

    if (!$response->successful()) {
      Log::error('Google OAuth token request failed', [
        'status' => $response->status(),
      ]);

      throw new RuntimeException(
        'Unable to obtain Google access token.'
      );
    }

    $accessToken = $response->json('access_token');

    if (!$accessToken) {
      throw new RuntimeException(
        'Google did not return an access token.'
      );
    }

    return $accessToken;
  }

  public function getOrCreateFolder(
    string $accessToken,
    string $folderName,
    string $parentId
  ): string {
    if (!$parentId) {
      throw new RuntimeException(
        'Google Drive parent folder ID is missing.'
      );
    }

    $escapedName = str_replace(
      ["\\", "'"],
      ["\\\\", "\\'"],
      $folderName
    );

    $response = Http::withToken($accessToken)
      ->timeout(30)
      ->retry(3, 1000)
      ->get("{$this->baseUrl}/files", [
        'q' => "name='{$escapedName}' and '{$parentId}' in parents and mimeType='application/vnd.google-apps.folder' and trashed=false",
        'fields' => 'files(id,name)',
        'pageSize' => 1,
      ]);

    if (!$response->successful()) {
      Log::error('Google Drive folder lookup failed', [
        'status' => $response->status(),
      ]);

      throw new RuntimeException(
        'Unable to find Google Drive folder.'
      );
    }

    $folderId = $response->json('files.0.id');

    if ($folderId) {
      return $folderId;
    }

    $create = Http::withToken($accessToken)
      ->timeout(30)
      ->post("{$this->baseUrl}/files", [
        'name' => $folderName,
        'mimeType' => 'application/vnd.google-apps.folder',
        'parents' => [$parentId],
      ]);

    if (!$create->successful()) {
      Log::error('Google Drive folder creation failed', [
        'status' => $create->status(),
      ]);

      throw new RuntimeException(
        'Unable to create Google Drive folder.'
      );
    }

    $folderId = $create->json('id');

    if (!$folderId) {
      throw new RuntimeException(
        'Google Drive did not return a folder ID.'
      );
    }

    return $folderId;
  }

  public function makePublic(
    string $accessToken,
    string $fileId
  ): void {
    $response = Http::withToken($accessToken)
      ->timeout(30)
      ->post(
        "{$this->baseUrl}/files/{$fileId}/permissions",
        [
          'type' => 'anyone',
          'role' => 'reader',
        ]
      );

    if (!$response->successful()) {
      Log::error('Google Drive public permission failed', [
        'file_id' => $fileId,
        'status' => $response->status(),
      ]);

      throw new RuntimeException(
        'Unable to make Google Drive file publicly accessible.'
      );
    }
  }

  public function upload(
    UploadedFile $file,
    string $folderName,
    ?string $parentFolderId = null,
    bool $public = true
  ): string {
    if (!$file->isValid()) {
      throw new RuntimeException(
        'The uploaded file is invalid.'
      );
    }

    $parentFolderId ??= config(
      'services.google.user_verification_folder_id'
    );

    if (!$parentFolderId) {
      throw new RuntimeException(
        'Google Drive verification folder is not configured.'
      );
    }

    $allowedMimeTypes = [
      'image/jpeg',
      'image/png',
      'image/webp',
      'application/pdf',
    ];

    $mimeType = $file->getMimeType();

    if (!in_array($mimeType, $allowedMimeTypes, true)) {
      throw new RuntimeException(
        'Unsupported file type.'
      );
    }

    if ($file->getSize() > 10 * 1024 * 1024) {
      throw new RuntimeException(
        'File exceeds the maximum allowed size of 10 MB.'
      );
    }

    $path = $file->getRealPath();

    if (!$path || !is_readable($path)) {
      throw new RuntimeException(
        'The uploaded file cannot be read.'
      );
    }

    $content = file_get_contents($path);

    if ($content === false) {
      throw new RuntimeException(
        'Unable to read uploaded file contents.'
      );
    }

    $accessToken = $this->token();

    $folderId = $this->getOrCreateFolder(
      $accessToken,
      $folderName,
      $parentFolderId
    );

    $extension = $file->guessExtension() ?: 'bin';

    $metadata = json_encode([
      'name' => Str::slug($folderName) . '_' . Str::uuid() . '.' . $extension,
      'mimeType' => $mimeType,
      'parents' => [$folderId],
    ], JSON_THROW_ON_ERROR);

    $boundary = 'boundary_' . bin2hex(random_bytes(16));

    $body =
      "--{$boundary}\r\n" .
      "Content-Type: application/json; charset=UTF-8\r\n\r\n" .
      $metadata . "\r\n" .
      "--{$boundary}\r\n" .
      "Content-Type: {$mimeType}\r\n\r\n" .
      $content . "\r\n" .
      "--{$boundary}--\r\n";

    $response = Http::withToken($accessToken)
      ->withBody(
        $body,
        "multipart/related; boundary={$boundary}"
      )
      ->timeout(120)
      ->post(
        'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,mimeType'
      );

    if (!$response->successful()) {
      Log::error('Google Drive upload failed', [
        'status' => $response->status(),
        'folder' => $folderName,
      ]);

      throw new RuntimeException(
        'Failed to upload file to Google Drive.'
      );
    }

    $fileId = $response->json('id');

    if (!$fileId) {
      throw new RuntimeException(
        'Google Drive did not return an uploaded file ID.'
      );
    }

    if ($public) {
      $this->makePublic($accessToken, $fileId);
    }

    return $fileId;
  }
}
