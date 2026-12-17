import { build } from 'esbuild';
import { copyFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dest = join(root, 'public/vendor/js');

// Since jQuery 4, attr('multiple') answers what the attribute says, which is nothing when it is
// written without a value. Selectize asks it whether a list takes more than one item, so it took
// every list for a single one, and sent a blank item when none was chosen.
const selectizeMultiple = {
  name: 'selectize-multiple',
  setup(builder) {
    builder.onLoad({ filter: /selectize[\\/]dist[\\/]js[\\/].*\.js$/ }, async ({ path }) => {
      const source = await readFile(path, 'utf8');
      const contents = source.replace(/\.attr\((['"])multiple\1\)/g, '.prop($1multiple$1)');

      if (contents === source) {
        throw new Error(`${path} no longer reads the attribute: remove this plugin`);
      }

      return { contents, loader: 'js' };
    });
  },
};

const result = await build({
  entryPoints: [join(root, 'scripts/vendor-entry.mjs')],
  bundle: true,
  minify: true,
  outfile: join(dest, 'vendor.bundle.min.js'),
  format: 'iife',
  target: ['es2020'],
  alias: {
    'jquery': join(root, 'node_modules/jquery/dist/jquery.js'),
    'moment': join(root, 'node_modules/moment/min/moment-with-locales.js'),
  },
  plugins: [selectizeMultiple],
  metafile: true,
});

// zxcvbn is lazy-loaded by zxcvbn-async.min.js at runtime — keep it separate.
copyFileSync(
  join(root, 'node_modules/zxcvbn/dist/zxcvbn.js'),
  join(dest, 'zxcvbn.min.js')
);

const out = Object.values(result.metafile.outputs)[0];
console.log(`vendor.bundle.min.js  ${(out.bytes / 1024).toFixed(0)} KB`);
console.log(`zxcvbn.min.js         ${(821792 / 1024).toFixed(0)} KB (copied)`);
