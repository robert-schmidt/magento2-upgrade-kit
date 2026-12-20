#!/usr/bin/env php
<?php
/**
 * Installs templates/SetupUpgradeNoImport.php (core setup:upgrade minus app:config:import) into a module of yours.
 *
 *   php upgrade-command.php <magento-root> <Vendor_Module> <command:name>
 *   e.g. php upgrade-command.php . Acme_Store acme:setup:upgrade
 *
 * Writes app/code/<Vendor>/<Module>/Console/Command/SetupUpgradeNoImport.php and adds the command to that module's
 * etc/di.xml: one <item> in its Magento\Framework\Console\CommandListInterface type when the file has one (a second
 * <type> of the same name in one file would replace the first), a new <type> block otherwise, a new di.xml when the
 * module has none. When the item would not end up in the one CommandListInterface "commands" array of the file, nothing
 * is written to di.xml and it exits 1. A class that differs from the template (an older kit) is written again. Running
 * it again changes nothing. Step 10 calls it when UPGRADE_COMMAND is set.
 * ponytail: modules under app/code only; for a module in vendor/ copy the template by hand (its header says how).
 */
[$_, $root, $module, $name] = $argv + [null, null, null, null];
if (!$root || !preg_match('/^([A-Z][A-Za-z0-9]*)_([A-Z][A-Za-z0-9]*)$/', (string)$module, $m) || !preg_match('/^[a-z][a-z0-9_-]*(:[a-z][a-z0-9_-]*)+$/', (string)$name)) {
    fwrite(STDERR, "usage: php upgrade-command.php <magento-root> <Vendor_Module> <command:name>\n");
    exit(2);
}
$dir = rtrim($root, '/') . "/app/code/$m[1]/$m[2]";
if (!is_file("$dir/registration.php")) {
    fwrite(STDERR, "no module $module under app/code ($dir/registration.php): nothing written\n");
    exit(1);
}
$ns = "$m[1]\\$m[2]\\Console\\Command";
$class = "$ns\\SetupUpgradeNoImport";
$write = function (string $file, string $content): void {
    if (@file_get_contents($file) === $content) { echo "  unchanged $file\n"; return; }
    @mkdir(dirname($file), 0775, true);
    if (file_put_contents($file, $content) === false) { fwrite(STDERR, "cannot write $file\n"); exit(1); }
    echo "  written   $file\n";
};
$write("$dir/Console/Command/SetupUpgradeNoImport.php", strtr((string)file_get_contents(__DIR__ . '/../templates/SetupUpgradeNoImport.php'),
    ['Vendor\\Module\\Console\\Command' => $ns, 'vendor:setup:upgrade' => $name]));

$item = '<item name="setupUpgradeNoImport" xsi:type="object">' . $class . '</item>';
$type = '<type name="Magento\Framework\Console\CommandListInterface">';
$block = "    $type\n        <arguments>\n            <argument name=\"commands\" xsi:type=\"array\">\n                $item\n            </argument>\n        </arguments>\n    </type>\n";
$di = "$dir/etc/di.xml";
$xml = is_file($di) ? (string)file_get_contents($di) : "<?xml version=\"1.0\"?>\n<config xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\" xsi:noNamespaceSchemaLocation=\"urn:magento:framework:ObjectManager/etc/config.xsd\">\n</config>\n";
if (!str_contains($xml, ">$class<")) {
    $at = strpos($xml, $type);
    $end = $at === false ? false : strpos($xml, '</type>', $at);
    // inside the module's existing command list: right after the opening tag of its "commands" array
    if ($end !== false && preg_match('~<argument\s+name="commands"[^>]*>[ \t]*\R?~', substr($xml, $at, $end - $at), $a, PREG_OFFSET_CAPTURE)) {
        $pos = $at + $a[0][1] + strlen($a[0][0]);
        $indent = preg_match('~\G([ \t]*)<item~', $xml, $i, 0, $pos) ? $i[1] : '                ';
        $xml = substr($xml, 0, $pos) . $indent . $item . "\n" . substr($xml, $pos);
    } elseif ($at === false && ($close = strrpos($xml, '</config>')) !== false) {
        $xml = substr($xml, 0, $close) . $block . substr($xml, $close);
    } else {
        fwrite(STDERR, "$di has a CommandListInterface type without a \"commands\" array (or no </config>): add this line by hand:\n  $item\n");
        exit(1);
    }
}
$dom = new DOMDocument();
if (!@$dom->loadXML($xml)) { fwrite(STDERR, "$di would not be well-formed XML after the change: nothing written to it\n"); exit(1); }
$xp = new DOMXPath($dom);
$xp->registerNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');
$t = "/config/type[@name='Magento\\Framework\\Console\\CommandListInterface']";
// one such type per file (config.xsd: uniqueType), and the item inside its "commands" array: anywhere else Magento
// rejects the file or never sees the command
if ($xp->query($t)->length !== 1 || $xp->query("$t/arguments/argument[@name='commands'][@xsi:type='array']/item[@xsi:type='object'][normalize-space(.)='$class']")->length !== 1) {
    fwrite(STDERR, "$di: the command would not sit in the one CommandListInterface \"commands\" array of the file: nothing written to it, add this line by hand:\n  $item\n");
    exit(1);
}
$write($di, $xml);
echo "  check     bin/magento $name --dry-run=1   must print \"app:config:import skipped\"\n";
