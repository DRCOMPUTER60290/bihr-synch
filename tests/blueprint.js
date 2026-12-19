// Boutique jetable uniquement. Les deux extensions doivent être montées dans Playground.
const fs = require('node:fs');
const read = file => fs.readFileSync(__dirname + '/' + file, 'utf8').replace(/^<\?php/, '');
const code = "<?php define('BIHR_TEST_STORE', true);\n" + read('image-queue.php.test') + '\n' + read('tasks.php.test') + '\n' + read('setup.php.test') + 'try {' + read('v3.php.test') + '} catch (Throwable $e) { echo (string) $e; exit(1); }';
console.log(JSON.stringify({steps: [
    {step:'activatePlugin', pluginPath:'woocommerce/woocommerce.php'},
    {step:'activatePlugin', pluginPath:'bihr-synch/bihr-woocommerce-importer.php'},
    {step:'runPHP', code}
]}));
