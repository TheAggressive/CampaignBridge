import { readFileSync } from 'node:fs';

const exceptions = JSON.parse(
  readFileSync(new URL('./npm-audit-exceptions.json', import.meta.url), 'utf8')
);

/** Compare a resolved resource with the exact vulnerable versions in the audit exceptions. */
export function bundledException(
  resource,
  entries = exceptions,
  read = readFileSync
) {
  if (typeof resource !== 'string') return null;
  const normalized = resource.replaceAll('\\', '/');
  for (const entry of entries) {
    const marker = `/node_modules/${entry.module}/`;
    const index = normalized.lastIndexOf(marker);
    if (index < 0) continue;

    const root = normalized.slice(0, index + marker.length);
    const manifest = JSON.parse(read(`${root}package.json`, 'utf8'));
    if (entry.versions.includes(manifest.version)) {
      return `${entry.module}@${manifest.version} (${entry.id})`;
    }
  }
  return null;
}

/** A build-tool exception is never permission to ship that dependency in a browser bundle. */
export class AuditBundlePlugin {
  apply(compiler) {
    if (compiler.options.mode !== 'production') return;
    compiler.hooks.afterCompile.tap('AuditBundlePlugin', compilation => {
      const examined = new Set();
      const violations = new Set();
      const inspect = module => {
        if (examined.has(module)) return;
        examined.add(module);
        const resource = module.resource ?? module.nameForCondition?.();
        const violation = bundledException(resource);
        if (violation) violations.add(violation);
        for (const inner of module.modules ?? []) inspect(inner);
      };

      for (const chunk of compilation.chunks) {
        for (const module of compilation.chunkGraph.getChunkModulesIterable(
          chunk
        )) {
          inspect(module);
        }
      }
      if (violations.size) {
        compilation.errors.push(
          new Error(
            `Browser bundles contain dependencies with temporary build-tool audit exceptions: ${[...violations].join(', ')}`
          )
        );
      }
    });
  }
}
