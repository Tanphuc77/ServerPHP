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
        if (empty($_FILES['file']['tmp_name'])) {
            Response::json(['error' => 'Missing file (field name: file)'], 400);
        }

        $storage = getenv('STORAGE_PATH') ?: 'storage';
        $projectId = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $rootPath = realpath(__DIR__ . '/../../');
        $projectPath = "$rootPath/$storage/projects/$projectId";

        $speechPath = "$projectPath/speech";
        $outputPath = "$projectPath/final-output";


        foreach ([$speechPath, $outputPath] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                Response::json(['error' => "Failed to create directory: $dir"], 500);
            }
        }


        $uploadedTmp = $_FILES['file']['tmp_name'];
        $excelPath = "$projectPath/source.xlsx";
        if (!move_uploaded_file($uploadedTmp, $excelPath)) {
            Response::json(['error' => 'Failed to store uploaded file'], 500);
        }


        $excel = new ExcelService();
        $df = $excel->read($excelPath);
        if ($df === null) {
            Response::json(['error' => 'Failed to read Excel'], 400);
        }

        $columns = $df['columns'];
        $rows = $df['rows'];
        // $excluded = ['1', '14'];
        $excluded = [];


        $requested = isset($_POST['columns'])
            ? array_filter(array_map('trim', explode(',', (string) $_POST['columns'])))
            : [];

        $available = $requested
            ? array_values(array_filter($requested, fn($c) => in_array($c, $columns, true) && !in_array($c, $excluded, true)))
            : array_values(array_filter($columns, fn($c) => !in_array($c, $excluded, true)));


        $voiceId = getenv('VOICE_ID') ?: 'GUDYcgRAONiI1nXDcNQQ';
        $modelId = getenv('MODEL_ID') ?: 'eleven_multilingual_v2';
        $tts = new TTSService();

        $remaining = $tts->getRemainingCredits();
        $estimate = 0;
        $toProcess = [];

        foreach ($available as $colName) {
            $outFile = "$speechPath/column_$colName.mp3";
            if (is_file($outFile)) {
                continue;
            }
            $text = $excel->prepareText($rows, $columns, $colName, 5);
            if ($text === null || trim($text) === '') {
                continue;
            }

            $estimate += mb_strlen($text, 'UTF-8');
            $toProcess[] = [$colName, $text, $outFile];
        }

        Response::json([
            'error' => 'quota_exceeded_predicted',
            'message' => 'Estimated characters exceed remaining credits',
            'remaining' => $remaining,
            'estimated' => $estimate,
            'hint' => 'Reduce selected columns or upgrade quota',
        ], 402);

        if ($remaining !== null && $estimate > $remaining) {
            Response::json([
                'error' => 'quota_exceeded_predicted',
                'message' => 'Estimated characters exceed remaining credits',
                'remaining' => $remaining,
                'estimated' => $estimate,
                'hint' => 'Reduce selected columns or upgrade quota',
            ], 402);
        }


        $batchSize = 2;
        $chunks = array_chunk($toProcess, $batchSize);

        ini_set('max_execution_time', 300);
        set_time_limit(300);

        foreach ($chunks as $batch) {
            $mh = curl_multi_init();
            $handles = [];

            foreach ($batch as [$colName, $text, $outFile]) {
                $ch = $tts->buildCurlHandle($voiceId, $modelId, $text);
                $fp = fopen($outFile, 'w');
                curl_setopt($ch, CURLOPT_FILE, $fp);
                curl_setopt($ch, CURLOPT_PRIVATE, $outFile);
                $handles[] = [$ch, $fp];
                curl_multi_add_handle($mh, $ch);
            }

            $running = null;
            do {
                curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh);
                }
            } while ($running > 0);

            foreach ($handles as [$ch, $fp]) {
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                fclose($fp);
            }
            curl_multi_close($mh);
        }


        set_time_limit(300);
        $audio = new AudioService();
        $result = $audio->stitch(
            $projectId . '/speech',
            $projectId . '/final-output',
            [
                'voice_speed' => 0.9,
                'fade_duration' => 3.0,
                'bell_volume' => 0.6,
                'pause_before_bell' => 2.0,
                'pause_after_bell' => 2.0,
            ]
        );

        $finalFile = $result['voice'] ?? null;
        if (!$finalFile || !is_file($finalFile)) {
            Response::json(['error' => 'Failed to stitch final audio'], 500);
        }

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

        $this->deleteFolder($rootPath . '/storage/projects/' . $projectId);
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
