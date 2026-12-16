<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$errors = [];
$required = ['composer.json', 'config/bites.php', 'src/KnowledgeServiceProvider.php', 'README.md'];
foreach ($required as $file) {
    if (! is_file($root.'/'.$file)) {
        $errors[] = 'Missing '.$file;
    }
}
$composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
if (($composer['name'] ?? null) !== 'rimba/knowledge') {
    $errors[] = 'Wrong Composer package name.';
}
$phpFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
foreach ($phpFiles as $phpFile) {
    if ($phpFile->isFile() && $phpFile->getExtension() === 'php') {
        $content = (string) file_get_contents($phpFile->getPathname());
        if (str_contains($content, 'Know'.'edge')) {
            $errors[] = 'Legacy package-name typo in '.$phpFile->getPathname();
        }
    }
}
if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors).PHP_EOL);
    exit(1);
}
echo "Package structure validated.\n";

## Dependencies
array (
  0 => 'App\\Models',
  1 => 'Carbon\\CarbonImmutable',
  2 => 'Carbon\\CarbonInterface',
  3 => 'Livewire\\Attributes',
  4 => 'PHPUnit\\Framework',
  5 => 'Packstub\\Flow',
  6 => 'Rimba\\Base',
  7 => 'Rimba\\Mesa',
  8 => 'Rimba\\Organization',
  9 => 'Rimba\\People',
  10 => 'Rimba\\PictureDatabase',
  11 => 'Rimba\\Position',
  12 => 'Rimba\\Request',
)

