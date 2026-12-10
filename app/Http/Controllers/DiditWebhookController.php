<?php

namespace App\Http\Controllers;

use App\Models\UserVerification;
use App\Services\GoogleDriveService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DiditWebhookController extends Controller
{
    public function __construct(
        protected GoogleDriveService $googleDrive
    ) {
    }

    public function handle(Request $request)
    {
        $payload = $request->getContent();
        $signature = $request->header('X-Signature-V2');

        if (!$this->isValidSignature($payload, $signature)) {
            Log::warning('Didit webhook: Invalid signature');

            return response()->json([
                'message' => 'Invalid signature',
            ], 401);
        }

        $data = json_decode($payload, true);

        if (!is_array($data)) {
            return response()->json([
                'message' => 'Invalid payload',
            ], 400);
        }

        $userId = data_get($data, 'vendor_data');

        if (!$userId) {
            return response()->json([
                'message' => 'Missing vendor_data',
            ], 400);
        }

        $status = data_get($data, 'status');

        $verification = data_get(
            $data,
            'decision.id_verifications.0',
            []
        );

        $liveness = data_get(
            $data,
            'decision.liveness_checks.0',
            []
        );

        if (!is_array($verification)) {
            $verification = [];
        }

        if (!is_array($liveness)) {
            $liveness = [];
        }

        $frontImage = null;
        $backImage = null;
        $faceImage = null;

        try {
            /*
            |--------------------------------------------------------------------------
            | Download Images
            |--------------------------------------------------------------------------
            */

            $frontImageUrl = data_get($verification, 'front_image');
            $backImageUrl = data_get($verification, 'back_image');
            $faceImageUrl = data_get($liveness, 'reference_image');

            if ($frontImageUrl) {
                $frontImage = $this->downloadTemporaryImage(
                    $frontImageUrl,
                    'front'
                );
            }

            if ($backImageUrl) {
                $backImage = $this->downloadTemporaryImage(
                    $backImageUrl,
                    'back'
                );
            }

            if ($faceImageUrl) {
                $faceImage = $this->downloadTemporaryImage(
                    $faceImageUrl,
                    'face'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Upload Images to Google Drive
            |--------------------------------------------------------------------------
            */

            $frontImageId = $frontImage
                ? $this->googleDrive->upload($frontImage, 'front')
                : null;

            $backImageId = $backImage
                ? $this->googleDrive->upload($backImage, 'back')
                : null;

            $faceImageId = null;
            $profilePictureId = null;

            if ($faceImage) {
                $faceImageId = $this->googleDrive->upload(
                    $faceImage,
                    'face'
                );

                $profilePictureId = $this->googleDrive->upload(
                    $faceImage,
                    'profile'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Save Verification
            |--------------------------------------------------------------------------
            */

            $userVerification = UserVerification::updateOrCreate(
                [
                    'user_id' => $userId,
                ],
                [
                    'id_type' => data_get($verification, 'document_type'),
                    'id_number' => data_get($verification, 'document_number'),
                    'full_name' => data_get($verification, 'full_name'),
                    'date_of_birth' => data_get($verification, 'date_of_birth'),
                    'address' => data_get($verification, 'address'),
                    'id_front_image' => $frontImageId,
                    'id_back_image' => $backImageId,
                    'face_image' => $faceImageId,
                    'status' => $status,
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Update User
            |--------------------------------------------------------------------------
            */

            $user = $userVerification->user;

            if (!$user) {
                Log::error('Didit webhook: User not found', [
                    'user_id' => $userId,
                    'session_id' => data_get($data, 'session_id'),
                ]);

                return response()->json([
                    'message' => 'User not found',
                ], 404);
            }

            $userUpdates = [];

            if ($profilePictureId) {
                $userUpdates['profile_picture'] = $profilePictureId;
            }

            if ($status === 'Approved') {
                $userUpdates['is_verified'] = true;

                $address = Str::lower(
                    data_get($verification, 'address', '')
                );

                $userUpdates['is_resident'] = Str::contains(
                    $address,
                    'opol'
                );
            } elseif ($status === 'Declined' || $status === 'Rejected') {
                $userUpdates['is_verified'] = false;
                $userUpdates['is_resident'] = false;
            }

            if (!empty($userUpdates)) {
                $user->update($userUpdates);
            }

            Log::info('Didit webhook processed successfully', [
                'user_id' => $userId,
                'session_id' => data_get($data, 'session_id'),
                'status' => $status,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Webhook processed successfully',
            ], 200);

        } catch (Throwable $e) {
            Log::error('Didit webhook processing failed', [
                'user_id' => $userId,
                'session_id' => data_get($data, 'session_id'),
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Webhook processing failed',
            ], 500);

        } finally {
            foreach ([
                $frontImage,
                $backImage,
                $faceImage,
            ] as $file) {
                if ($file instanceof UploadedFile) {
                    $path = $file->getRealPath();

                    if ($path && File::exists($path)) {
                        File::delete($path);
                    }
                }
            }
        }
    }

    private function isValidSignature(
        string $payload,
        ?string $signature
    ): bool {
        $secret = config('services.didit.webhook_secret');

        if (!$signature || !$secret) {
            return false;
        }

        $expected = hash_hmac(
            'sha256',
            $payload,
            $secret
        );

        return hash_equals($expected, $signature);
    }

    private function downloadTemporaryImage(
        string $url,
        string $name
    ): UploadedFile {
        $response = Http::timeout(30)
            ->retry(3, 1000)
            ->get($url);

        if (!$response->successful()) {
            throw new \RuntimeException(
                "Failed to download {$name} image. HTTP {$response->status()}"
            );
        }

        $contentType = strtolower(
            trim(explode(';', $response->header('Content-Type') ?? '')[0])
        );

        $extension = match ($contentType) {
            'image/jpeg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new \RuntimeException(
                "Invalid {$name} image content type: {$contentType}"
            ),
        };

        $filename = $name . '_' . Str::uuid() . '.' . $extension;

        $directory = storage_path('app/temp');

        File::ensureDirectoryExists($directory);

        $path = $directory . '/' . $filename;

        File::put($path, $response->body());

        return new UploadedFile(
            $path,
            $filename,
            $contentType,
            null,
            true
        );
    }
}
