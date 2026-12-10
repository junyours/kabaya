<?php

namespace App\Jobs;

use App\Models\UserVerification;
use App\Services\GoogleDriveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ProcessDiditWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 180;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public array $data
    ) {
    }

    public function handle(GoogleDriveService $googleDrive): void
    {
        $userId = data_get($this->data, 'vendor_data');
        $sessionId = data_get($this->data, 'session_id');
        $eventId = data_get($this->data, 'event_id');
        $status = data_get($this->data, 'status');

        if (!$userId || !$status) {
            Log::warning('Didit webhook: Missing required data', [
                'session_id' => $sessionId,
                'event_id' => $eventId,
            ]);

            return;
        }

        $verification = data_get(
            $this->data,
            'decision.id_verifications.0',
            []
        );

        $liveness = data_get(
            $this->data,
            'decision.liveness_checks.0',
            []
        );

        $verification = is_array($verification) ? $verification : [];
        $liveness = is_array($liveness) ? $liveness : [];

        $temporaryFiles = [];

        try {
            $userVerification = UserVerification::firstOrNew([
                'user_id' => $userId,
            ]);

            $user = $userVerification->user;

            if (!$user) {
                Log::error('Didit webhook: User not found', [
                    'user_id' => $userId,
                    'session_id' => $sessionId,
                    'event_id' => $eventId,
                ]);

                return;
            }

            $frontImageUrl = data_get($verification, 'front_image');
            $backImageUrl = data_get($verification, 'back_image');
            $faceImageUrl = data_get($liveness, 'reference_image');

            $userVerification->fill([
                'id_type' => data_get(
                    $verification,
                    'document_type',
                    $userVerification->id_type
                ),
                'id_number' => data_get(
                    $verification,
                    'document_number',
                    $userVerification->id_number
                ),
                'full_name' => data_get(
                    $verification,
                    'full_name',
                    $userVerification->full_name
                ),
                'date_of_birth' => data_get(
                    $verification,
                    'date_of_birth',
                    $userVerification->date_of_birth
                ),
                'address' => data_get(
                    $verification,
                    'address',
                    $userVerification->address
                ),
                'status' => $status,
            ]);

            $userVerification->save();

            /*
             * FRONT ID IMAGE
             */
            if ($frontImageUrl && !$userVerification->id_front_image) {
                $frontImage = $this->downloadTemporaryImage(
                    $frontImageUrl,
                    'front'
                );

                $temporaryFiles[] = $frontImage;

                $userVerification->id_front_image = $googleDrive->upload(
                    $frontImage,
                    'front',
                    null,
                    true
                );

                $userVerification->save();
            }

            /*
             * BACK ID IMAGE
             */
            if ($backImageUrl && !$userVerification->id_back_image) {
                $backImage = $this->downloadTemporaryImage(
                    $backImageUrl,
                    'back'
                );

                $temporaryFiles[] = $backImage;

                $userVerification->id_back_image = $googleDrive->upload(
                    $backImage,
                    'back',
                    null,
                    true
                );

                $userVerification->save();
            }

            /*
             * FACE IMAGE
             */
            if ($faceImageUrl && !$userVerification->face_image) {
                $faceImage = $this->downloadTemporaryImage(
                    $faceImageUrl,
                    'face'
                );

                $temporaryFiles[] = $faceImage;

                $userVerification->face_image = $googleDrive->upload(
                    $faceImage,
                    'face',
                    null,
                    true
                );

                $userVerification->save();

                /*
                 * Keep the profile copy private as well.
                 * Do not expose biometric images publicly.
                 */
                $profilePictureId = $googleDrive->upload(
                    $faceImage,
                    'profile',
                    null,
                    true
                );

                $user->update([
                    'profile_picture' => $profilePictureId,
                ]);
            }

            /*
             * USER VERIFICATION STATUS
             */
            $userUpdates = [];

            if ($status === 'Approved') {
                $address = Str::lower(
                    data_get($verification, 'address', '')
                );

                $userUpdates['is_verified'] = true;

                $userUpdates['is_resident'] = Str::contains(
                    $address,
                    'opol'
                );
            } elseif (in_array($status, ['Declined', 'Rejected'], true)) {
                $userUpdates['is_verified'] = false;
                $userUpdates['is_resident'] = false;
            }

            if ($userUpdates) {
                $user->update($userUpdates);
            }

            Log::info('Didit webhook processed successfully', [
                'user_id' => $userId,
                'session_id' => $sessionId,
                'event_id' => $eventId,
                'status' => $status,
            ]);

        } catch (Throwable $e) {
            Log::error('Didit webhook job failed', [
                'user_id' => $userId,
                'session_id' => $sessionId,
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);

            throw $e;

        } finally {
            foreach ($temporaryFiles as $file) {
                $path = $file->getRealPath();

                if ($path && File::exists($path)) {
                    File::delete($path);
                }
            }
        }
    }

    private function downloadTemporaryImage(
        string $url,
        string $name
    ): UploadedFile {
        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            parse_url($url, PHP_URL_SCHEME) !== 'https'
        ) {
            throw new RuntimeException(
                "Invalid {$name} image URL."
            );
        }

        $response = Http::timeout(30)
            ->retry(3, 1000)
            ->get($url);

        if (!$response->successful()) {
            throw new RuntimeException(
                "Failed to download {$name} image. HTTP {$response->status()}"
            );
        }

        $content = $response->body();

        if (strlen($content) > 10 * 1024 * 1024) {
            throw new RuntimeException(
                "{$name} image exceeds the 10 MB limit."
            );
        }

        $contentType = strtolower(
            trim(
                explode(
                    ';',
                    $response->header('Content-Type') ?? ''
                )[0]
            )
        );

        $extension = match ($contentType) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException(
                "Invalid {$name} image content type."
            ),
        };

        $filename = $name . '_' . Str::uuid() . '.' . $extension;

        $directory = storage_path('app/temp');

        File::ensureDirectoryExists($directory);

        $path = $directory . '/' . $filename;

        if (File::put($path, $content) === false) {
            throw new RuntimeException(
                "Unable to save temporary {$name} image."
            );
        }

        return new UploadedFile(
            $path,
            $filename,
            $contentType,
            null,
            true
        );
    }
}
