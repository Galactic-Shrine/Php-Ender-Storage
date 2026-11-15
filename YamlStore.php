<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Storage;

final class YamlStore extends FileStore
{
    public function __construct(string $Directory) { parent::__construct($Directory, 'yaml'); }
}
