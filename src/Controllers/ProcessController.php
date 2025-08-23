<?php

declare(strict_types=1);
namespace App\Controllers;

use App\Services\ExcelService;
use App\Services\TTSService;
use App\Services\AudioService;
use App\Utils\Response;
use Symfony\Component\Process\Process;

final class ProcessController
{

    public function deleteFolder($folderPath)
    {
        if (!is_dir($folderPath)) {
            return false;
        }

        $files = array_diff(scandir($folderPath), ['.', '..']);

        foreach ($files as $file) {
            $filePath = $folderPath . DIRECTORY_SEPARATOR . $file;

            if (is_dir($filePath)) {
                $this->deleteFolder($filePath);
            } else {
                unlink($filePath);
            }
        }

        return rmdir($folderPath);
    }



    public function process(): void
    {

        if (!isset($_FILES['file'])) {
            Response::json(['error' => 'Missing file (field name: file)'], 400);
        }

        $storage = getenv('STORAGE_PATH') ?: 'storage';
        $projectId = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $root_path = realpath(__DIR__ . '/../../');

        //////
        $projectPath = __DIR__ . '/../../' . $storage . '/projects/' . $projectId;

        $speechPath = $projectPath . '/speech';


        $outputPath = $projectPath . '/final-output';
        @mkdir($speechPath, 0777, true);
        @mkdir($outputPath, 0777, true);

        $uploadedTmp = $_FILES['file']['tmp_name'];
        $excelPath = $projectPath . '/source.xlsx';
        if (!move_uploaded_file($uploadedTmp, $excelPath)) {
            Response::json(['error' => 'Failed to store uploaded file'], 500);
        }

        $excel = new ExcelService();
        $df = $excel->read($excelPath);
        if ($df === null) {
            Response::json(['error' => 'Failed to read Excel'], 400);
        }

        $voiceId = getenv('VOICE_ID') ?: 'GUDYcgRAONiI1nXDcNQQ';
        $modelId = getenv('MODEL_ID') ?: 'eleven_multilingual_v2';
        $tts = new TTSService();

        $columns = $df['columns'];
        $rows = $df['rows'];
        $excluded = ['1', '14'];


        $requested = isset($_POST['columns']) ? array_filter(array_map('trim', explode(',', (string) $_POST['columns']))) : [];
        if ($requested) {
            $available = array_values(array_filter($requested, fn($c) => in_array($c, $columns, true) && !in_array($c, $excluded, true)));
        } else {
            $available = array_values(array_filter($columns, fn($c) => !in_array($c, $excluded, true)));
        }


        $remaining = $tts->getRemainingCredits();
        $estimate = 0;
        $toProcess = [];
        foreach ($available as $colName) {
            $outFile = $speechPath . '/column_' . $colName . '.mp3';
            if (is_file($outFile)) {
                continue;
            }
            $text = $excel->prepareText($rows, $columns, $colName, 4);
            if ($text === null) {
                continue;
            }
            $estimate += strlen($text);
            $toProcess[] = [$colName, $text, $outFile];
        }

        if ($remaining !== null && $estimate > $remaining) {
            Response::json([
                'error' => 'quota_exceeded_predicted',
                'message' => 'Estimated characters exceed remaining credits',
                'remaining' => $remaining,
                'estimated' => $estimate,
                'hint' => 'Reduce selected columns or upgrade quota',
            ], 402);
        }



        //////
        foreach ($toProcess as [$colName, $text, $outFile]) {
            $tts->synthesizeToFile($voiceId, $modelId, $text, $outFile);
        }



        $audio = new AudioService();

        $result = $audio->stitch(
            $projectId . "/speech/",
            $projectId,
            [
                'voice_speed' => (float) (getenv('VOICE_SPEED') ?: '0.9'),
                'bg_volume' => (float) (getenv('BG_VOLUME') ?: '0.3'),
                'fade_duration' => (float) (getenv('FADE_DURATION') ?: '3'),
                'bell_volume' => (float) (getenv('BELL_VOLUME') ?: '0.6'),
                'pause_before_bell' => (float) (getenv('PAUSE_BEFORE_BELL') ?: '2'),
                'pause_after_bell' => (float) (getenv('PAUSE_AFTER_BELL') ?: '2'),
            ]
        );

        $SUPABASE_URL = $_ENV['SUPABASE_URL'];
        $SUPABASE_KEY = $_ENV['SUPABASE_KEY'];
        $BUCKET = "audio-sessions";

        $voicePath = $result['voice'];
        $fileData = file_get_contents($voicePath);


        $fileName = time() . '-' . preg_replace('/[^a-zA-Z0-9.-]/', '_', basename($voicePath));

        function uploadToSupabase($bucket, $fileName, $fileData, $SUPABASE_URL, $SUPABASE_KEY)
        {
            $uploadUrl = "{$SUPABASE_URL}/storage/v1/object/{$bucket}/{$fileName}";

            $ch = curl_init($uploadUrl);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer {$SUPABASE_KEY}",
                "Content-Type: audio/mpeg",
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fileData);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return [
                'success' => $httpCode >= 200 && $httpCode < 300,
                'http_code' => $httpCode,
                'response' => $response
            ];
        }

        // Upload voice
        $voiceUpload = uploadToSupabase($BUCKET, $fileName, $fileData, $SUPABASE_URL, $SUPABASE_KEY);
        if (!$voiceUpload['success']) {
            Response::json([
                "status" => "error",
                "stage" => "upload_voice",
                "http_code" => $voiceUpload['http_code'],
                "response" => json_decode($voiceUpload['response'], true)
            ], 500);
        }


        $insertData = [
            "script" => $_POST['script'] ?? null,
            "audio_url" => "/{$BUCKET}/{$fileName}",
            "background_audio_id" => $_POST['bg_audio'] ?? null,
            "status" => "completed",
            "questionnaire_data" => new \stdClass(),
            "user_id" => null
        ];

        $ch = curl_init("{$SUPABASE_URL}/rest/v1/hy_audio");
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$SUPABASE_KEY}",
            "apikey: {$SUPABASE_KEY}",
            "Content-Type: application/json"
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($insertData));

        $dbResponse = curl_exec($ch);
        $dbHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $this->deleteFolder($root_path . '/storage/projects/' . $projectId);

        if ($dbHttpCode >= 200 && $dbHttpCode < 300) {
            Response::json([
                "status" => "ok",
                "voice_file" => $fileName,
                "db_response" => json_decode($dbResponse, true)
            ]);
        } else {
            Response::json([
                "status" => "error",
                "stage" => "db_insert",
                "http_code" => $dbHttpCode,
                "response" => json_decode($dbResponse, true)
            ], 500);
        }




        Response::json([
            'project_id' => $projectId,
            'estimated_characters' => $estimate,
            'remaining_credits' => $remaining,
            'paths' => $result,
        ]);
    }
}
