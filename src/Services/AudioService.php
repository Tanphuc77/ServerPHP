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

    private function getDuration(string $file): float
    {
        $cmd = [
            'ffprobe',
            '-v',
            'error',
            '-show_entries',
            'format=duration',
            '-of',
            'default=noprint_wrappers=1:nokey=1',
            $file
        ];
        $output = trim(shell_exec(implode(" ", $cmd)));
        return (float) $output;
    }


    public function stitch(string $speechDir, string $outputDir, array $opts): array
    {
        $this->assertBinary('ffmpeg');

        $introOutroDir = $this->rootDir . '/intro-outro-audio';
        $effectsDir = $this->rootDir . '/effects-audio';
        $root_path = realpath(__DIR__ . '/../../');

        $tempDir = $root_path . '/storage/projects/' . $outputDir . '/tmp';
        @mkdir($root_path . '/storage/projects/' . $outputDir, 0777, true);
        @mkdir($tempDir, 0777, true);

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
        $bellVolume = (float) ($opts['bell_volume'] ?? 0.6);
        $pauseBefore = (float) ($opts['pause_before_bell'] ?? 2.0);
        $pauseAfter = (float) ($opts['pause_after_bell'] ?? 2.0);

        $inputs = [];
        $filters = [];
        $concatInputs = [];
        $inputIndex = 0;

        foreach ($sequence as $idx => $item) {
            if (is_array($item)) {
                [$a, $b] = $item;
                $fileA = $root_path . "/storage/projects/$speechDir/column_$a.mp3";
                $fileB = $root_path . "/storage/projects/$speechDir/column_$b.mp3";
                if (!is_file($fileA) || !is_file($fileB))
                    continue;

                $durA = $this->getDuration($fileA);
                $durB = $this->getDuration($fileB);

                $padDur = ceil(abs($durA - $durB));

                $inputs[] = "-i";
                $inputs[] = $fileA;
                $inputs[] = "-i";
                $inputs[] = $fileB;

                $filters[] = "[$inputIndex]asetrate=44100*{$voiceSpeed},aresample=44100,atempo=1,"
                    . "pan=mono|c0=c0,apad=pad_dur={$padDur}[a{$idx}]";

                $filters[] = "[" . ($inputIndex + 1) . "]asetrate=44100*{$voiceSpeed},aresample=44100,atempo=1,"
                    . "pan=mono|c0=c0,apad=pad_dur={$padDur}[b{$idx}]";

                $filters[] = "[a{$idx}][b{$idx}]amerge=inputs=2[track{$idx}]";

                $concatInputs[] = "[track{$idx}]";
                $inputIndex += 2;

            } else {
                $col = (string) $item;
                // $src = ($col === '1') ? $intro : (($col === '14') ? $outro : $root_path . "/storage/projects/$speechDir/column_$col.mp3");
                $src = $root_path . "/storage/projects/$speechDir/column_$col.mp3";

                if (!is_file($src))
                    continue;

                $inputs[] = "-i";
                $inputs[] = $src;
                $filters[] = "[$inputIndex]asetrate=44100*{$voiceSpeed},aresample=44100,atempo=1,pan=stereo|c0=c0|c1=c0[track{$idx}]";

                $sectionNum = $idx + 1;
                if (is_file($bell) && ($sectionNum % 2 === 1)) {
                    $inputs[] = "-i";
                    $inputs[] = $bell;
                    $filters[] = "[" . ($inputIndex + 1) . "]volume={$bellVolume}[bell{$idx}]";
                    $filters[] = "anullsrc=r=44100:cl=stereo:d={$pauseBefore}[silb_before{$idx}]";
                    $filters[] = "anullsrc=r=44100:cl=stereo:d={$pauseAfter}[silb_after{$idx}]";

                    $concatInputs[] = "[silb_before{$idx}]";
                    $concatInputs[] = "[bell{$idx}]";
                    $concatInputs[] = "[silb_after{$idx}]";
                    $concatInputs[] = "[track{$idx}]";

                    $inputIndex += 2;
                } else {
                    $concatInputs[] = "[track{$idx}]";
                    $inputIndex++;
                }
            }
        }

        $filterStr = implode(";", $filters) . ";" . implode("", $concatInputs) . "concat=n=" . count($concatInputs) . ":v=0:a=1[out]";

        $voiceTrack = $root_path . "/storage/projects/$outputDir/hypnosis_voice.mp3";

        $cmd = ['ffmpeg', '-y', ...$inputs, '-filter_complex', $filterStr, '-map', '[out]', '-c:a', 'libmp3lame', '-b:a', '192k', $voiceTrack];
        $this->run($cmd);

        $voiceNorm = $tempDir . '/voice_norm.mp3';
        $cmd = ['ffmpeg', '-y', '-i', $voiceTrack, '-filter:a', 'loudnorm', $voiceNorm];
        $this->run($cmd);
        rename($voiceNorm, $voiceTrack);

        return ['voice' => $voiceTrack];
    }



    private function concat(array $files, string $out)
    {
        $list = tempnam(sys_get_temp_dir(), 'ff');
        file_put_contents($list, implode("\n", array_map(fn($f) => "file '$f'", $files)));
        $this->run(['ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $list, '-c', 'copy', $out]);
        unlink($list);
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
