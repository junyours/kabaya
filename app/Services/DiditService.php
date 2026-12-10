<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class DiditService
{
  private string $baseUrl = 'https://verification.didit.me/v3';

  private function request()
  {
    $apiKey = config('services.didit.api_key');

    if (!$apiKey) {
      throw new RuntimeException('Didit API key is not configured.');
    }

    return Http::withHeaders([
      'x-api-key' => $apiKey,
      'Accept' => 'application/json',
      'Content-Type' => 'application/json',
    ])->timeout(30);
  }

  public function createSession(int|string $userId): array
  {
    $workflowId = config('services.didit.workflow_id');

    if (!$workflowId) {
      throw new RuntimeException('Didit workflow ID is not configured.');
    }

    $response = $this->request()->post(
      $this->baseUrl . '/session/',
      [
        'workflow_id' => $workflowId,
        'vendor_data' => (string) $userId,
      ]
    );

    if (!$response->successful()) {
      throw new RuntimeException(
        'Didit session creation failed: HTTP ' .
        $response->status() . ' - ' . $response->body()
      );
    }

    $data = $response->json();

    if (!is_array($data) || empty($data['session_id']) || empty($data['url'])) {
      throw new RuntimeException('Didit returned an invalid session response.');
    }

    return $data;
  }

  public function getSession(string $sessionId): array
  {
    $response = $this->request()->get(
      $this->baseUrl . '/session/' . urlencode($sessionId) . '/decision/'
    );

    if (!$response->successful()) {
      throw new RuntimeException(
        'Didit decision request failed: HTTP ' .
        $response->status() . ' - ' . $response->body()
      );
    }

    $data = $response->json();

    if (!is_array($data)) {
      throw new RuntimeException('Didit returned an invalid decision response.');
    }

    return $data;
  }
}