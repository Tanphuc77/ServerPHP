<?php

declare(strict_types=1);

namespace App\Services;

use Symfony\Component\Process\Process;
use App\Utils\Response;


final class AudioService
{
    private string $rootDir;

    public function __construct()
    {
        $this->rootDir = realpath(__DIR__ . '/../../') ?: __DIR__ . '/../../';
    }

    private function assertBinary(string $bin): void
    {
        $p = new Process(['which', $bin]);
        $p->run();
        if ($p->getExitCode() !== 0) {
            throw new \RuntimeException("Binary not found: {$bin}");
        }
    }

    public function stitch(string $speechDir, string $outputDir, array $opts): array
    {



        $this->assertBinary('ffmpeg');

        $introOutroDir = $this->rootDir . '/intro-outro-audio';
        // $backgroundDir = $this->rootDir . '/background-audio';
        $effectsDir = $this->rootDir . '/effects-audio';

        $root_path = realpath(__DIR__ . '/../../');

        $tempDir = $root_path . '/storage/projects/' . $outputDir . '/tmp';



        @mkdir($root_path . '/storage/projects/' . $outputDir, 0777, true);

        $sequence = [
            '1',
            ['2a', '2b'],
            '3',
            ['4a', '4b'],
            '5',
            ['6a', '6b'],
            '7',
            ['8a', '8b'],
            '9',
            ['10a', '10b'],
            '11',
            ['12a', '12b'],
            '13',
            '14'
        ];

        $bell = $effectsDir . '/bell-15s.mp3';
        $intro = $introOutroDir . '/column_1.mp3';
        $outro = $introOutroDir . '/column_14.mp3';

        $voiceSpeed = (float) ($opts['voice_speed'] ?? 0.9);
        // $bgVolume = (float) ($opts['bg_volume'] ?? 0.3);
        $fadeSec = (float) ($opts['fade_duration'] ?? 3.0);
        $bellVolume = (float) ($opts['bell_volume'] ?? 0.6);
        $pauseBefore = (float) ($opts['pause_before_bell'] ?? 2.0);
        $pauseAfter = (float) ($opts['pause_after_bell'] ?? 2.0);


        @mkdir($tempDir, 0777, true);


        $sections = [];
        foreach ($sequence as $idx => $item) {
            if (is_array($item)) {
                [$a, $b] = $item;

                $fileA = $root_path . '/storage/projects/' . $speechDir . '/column_' . $a . '.mp3';
                $fileB = $root_path . '/storage/projects/' . $speechDir . '/column_' . $b . '.mp3';

                if (!is_file($fileA) || !is_file($fileB)) {
                    continue;
                }

                $aLeft = $tempDir . "/section_" . ($idx + 1) . "_A_left.mp3";
                $bRight = $tempDir . "/section_" . ($idx + 1) . "_B_right.mp3";
                $out = $tempDir . "/section_" . ($idx + 1) . "_stereo.mp3";

                // A → left only
                $this->run([
                    'ffmpeg',
                    '-y',
                    '-i',
                    $fileA,
                    '-af',
                    "asetrate=44100*{$voiceSpeed},aresample=44100,atempo=1,pan=stereo|c0=c0|c1=0*c0",
                    '-b:a',
                    '192k',
                    $aLeft
                ]);

                // B → right only
                $this->run([
                    'ffmpeg',
                    '-y',
                    '-i',
                    $fileB,
                    '-af',
                    "asetrate=44100*{$voiceSpeed},aresample=44100,atempo=1,pan=stereo|c0=0*c0|c1=c0",
                    '-b:a',
                    '192k',
                    $bRight
                ]);

                // Concat A_left + B_right
                $concatList = $tempDir . "/list_{$idx}.txt";
                file_put_contents(
                    $concatList,
                    "file '" . realpath($aLeft) . "'\n" .
                    "file '" . realpath($bRight) . "'\n"
                );

                $this->run([
                    'ffmpeg',
                    '-y',
                    '-f',
                    'concat',
                    '-safe',
                    '0',
                    '-i',
                    $concatList,
                    '-c',
                    'copy',
                    $out
                ]);

                $sections[] = $out;

            } else {

                $col = (string) $item;
                if ($col === '1') {
                    $src = $intro;
                } elseif ($col === '14') {
                    $src = $outro;
                } else {
                    $src = $root_path . '/storage/projects/' . $speechDir . '/column_' . $col . '.mp3';
                }
                if (!is_file($src)) {
                    continue;
                }
                $out = $tempDir . "/section_" . ($idx + 1) . "_mono.mp3";
                // speed adjust without pitch change approximation: asetrate + atempo
                $cmd = [
                    'ffmpeg',
                    '-y',
                    '-i',
                    $src,
                    '-filter:a',
                    "asetrate=44100*{$voiceSpeed},aresample=44100,atempo=1",
                    '-b:a',
                    '192k',
                    $out
                ];
                $this->run($cmd);

                // Add bell and pauses for odd-numbered sections (1-based)
                $sectionNum = $idx + 1;
                if (is_file($bell) && ($sectionNum % 2 === 1)) {
                    $outWithBell = $tempDir . "/section_" . ($idx + 1) . "_bell.mp3";
                    $silBefore = $tempDir . "/sil_before_{$idx}.mp3";
                    $silAfter = $tempDir . "/sil_after_{$idx}.mp3";
                    $this->run(['ffmpeg', '-y', '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=mono', '-t', (string) $pauseBefore, $silBefore]);
                    $this->run(['ffmpeg', '-y', '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=mono', '-t', (string) $pauseAfter, $silAfter]);

                    $bellAdj = $tempDir . "/bell_{$idx}.mp3";
                    // volume adjustment via volume filter (bellVolume relative)
                    $this->run(['ffmpeg', '-y', '-i', $bell, '-filter:a', 'volume=' . (string) $bellVolume, $bellAdj]);

                    // concat: silBefore + bellAdj + silAfter + out
                    $concatList = $tempDir . "/list_{$idx}.txt";
                    file_put_contents(
                        $concatList,
                        "file '" . realpath($silBefore) . "'\n" .
                        "file '" . realpath($bellAdj) . "'\n" .
                        "file '" . realpath($silAfter) . "'\n" .
                        "file '" . realpath($out) . "'\n"
                    );

                    $this->run(['ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $concatList, '-c', 'copy', $outWithBell]);
                    $out = $outWithBell;
                }
                $sections[] = $out;
            }
        }



        // Concatenate all sections into one voice track
        $voiceConcatTxt = $tempDir . '/voice_concat.txt';
        $voiceTrack = $root_path . '/storage/projects/' . $outputDir . '/hypnosis_voice.mp3';
        $lines = array_map(fn($f) => "file '" . realpath($f) . "'", $sections);
        file_put_contents($voiceConcatTxt, implode("\n", $lines) . "\n");
        ini_set('max_execution_time', 300); // 300 giây
        // $this->run(['ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $voiceConcatTxt, '-c', 'copy', $voiceTrack]);
        $this->run(['ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $voiceConcatTxt, '-c:a', 'libmp3lame', '-b:a', '192k', $voiceTrack]);


        // Background loop and fades
        // $bgFiles = glob($backgroundDir . '/*.mp3');
        // if (!$bgFiles) {
        //     throw new \RuntimeException('No background music found in background-audio');
        // }



        // $bg = $bgFiles[0];



        // $voiceDur = $this->durationSeconds($voiceTrack);
        // $bgLooped = $tempDir . '/bg_looped.mp3';
        // Loop by trimming a long adelay/aloop is complex; simpler: atempo trick not for extend. We'll concat copies
        // $copies = max(1, (int) ceil($voiceDur / max(1.0, $this->durationSeconds($bg))));
        // $bgList = $tempDir . '/bg_list.txt';
        // $bgLines = array_fill(0, $copies, "file '$bg'");
        // file_put_contents($bgList, implode("\n", $bgLines) . "\n");
        // $this->run(['ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $bgList, '-c', 'copy', $bgLooped]);
        // Trim to exact duration and apply fades and volume
        // $bgFaded = $tempDir . '/bg_faded.mp3';
        // $this->run([
        //     'ffmpeg',
        //     '-y',
        //     '-i',
        //     $bgLooped,
        //     '-t',
        //     (string) $voiceDur,
        //     '-filter:a',
        //     'afade=t=in:st=0:d=' . (string) $fadeSec . ',afade=t=out:st=' . max(0.0, $voiceDur - $fadeSec) . ':d=' . (string) $fadeSec . ',volume=' . (string) $bgVolume,
        //     $bgFaded
        // ]);

        // Normalize voice and bg (approx via loudnorm)
        $voiceNorm = $tempDir . '/voice_norm.mp3';
        // $bgNorm = $tempDir . '/bg_norm.mp3';
        $this->run(['ffmpeg', '-y', '-i', $voiceTrack, '-filter:a', 'loudnorm', $voiceNorm]);
        // $this->run(['ffmpeg', '-y', '-i', $bgFaded, '-filter:a', 'loudnorm', $bgNorm]);

        // Export final files
        rename($voiceNorm, $voiceTrack);
        // $bgOut = $root_path . '/storage/projects/' . $outputDir . '/hypnosis_background.mp3';
        // rename($bgNorm, $bgOut);

        return [
            'voice' => $voiceTrack,
            // 'background' => $bgOut,
        ];
    }

    private function durationSeconds(string $file): float
    {
        $p = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $file]);
        $p->run();
        if ($p->getExitCode() !== 0) {
            return 0.0;
        }
        return (float) trim($p->getOutput());
    }

    private function run(array $cmd): void
    {
        $p = new Process($cmd);
        $p->setTimeout(3600);
        $p->run();
        if ($p->getExitCode() !== 0) {
            throw new \RuntimeException('Command failed: ' . implode(' ', $cmd) . '\n' . $p->getErrorOutput());
        }
    }
}
