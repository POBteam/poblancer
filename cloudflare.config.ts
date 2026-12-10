import { bindings, defineConfig, defineWorker } from "cf/config";
import { createWorkersCacheConfig } from "@vinext/cloudflare/cache/config";

const cache = await createWorkersCacheConfig();

export default defineConfig({
  worker: defineWorker({
    ...cache,
    name: "poblancer",
    entrypoint: "vinext/server/fetch-handler",
    compatibilityDate: "2026-11-05",
    compatibilityFlags: ["nodejs_compat"],
    assets: {
      htmlHandling: "none",
      notFoundHandling: "none",
      runWorkerFirst: [
        "/*",
        "!/_next/static/*",
        "!/*/_next/static/*",
        "!/about-assets/*",
        "!/brand/*",
        "!/brand.png",
        "!/downloads/*",
        "!/fonts/*",
        "!/images/*",
        "!/job-assets/*",
        "!/legacy/*",
        "!/pob-favicon.png",
        "!/project-assets/*",
        "!/service-assets/*",
      ],
    },
    env: {
      ...cache.env,
      ASSETS: bindings.assets(),
    },
  }),
});
