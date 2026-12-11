<?php
// PrestaShop's Config defines its rules in getRules(), which ignores setRules(), so changes to them go through a subclass.
$config = new class extends PrestaShop\CodingStandards\CsFixer\Config {
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            // The PrestaShop validator rejects a blank line between the opening tag and the license header.
            'blank_line_after_opening_tag' => false,
        ]);
    }
};

/** @var \Symfony\Component\Finder\Finder $finder */
$finder = $config
    ->setUsingCache(true)
    ->getFinder();

$finder->in(__DIR__)->exclude(['vendor', 'build']);

return $config;
