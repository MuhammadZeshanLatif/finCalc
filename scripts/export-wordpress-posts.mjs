import { writeFileSync } from "node:fs";
import path from "node:path";
import { createClient } from "@supabase/supabase-js";
import { createServer, loadEnv } from "vite";

const destination = process.argv[2];
if (!destination) throw new Error("Pass a private destination for the export JSON.");
if (!path.isAbsolute(destination)) throw new Error("Use an absolute destination outside the repository.");
const relative = path.relative(process.cwd(), destination);
if (!relative.startsWith("..") && !path.isAbsolute(relative)) {
  throw new Error("The export contains scheduled and draft posts. Save it outside the repository.");
}

const env = loadEnv("production", process.cwd(), "");
if (!env.SUPABASE_SERVICE_ROLE_KEY) throw new Error("Supabase service role access is required to include scheduled and draft posts.");
const db = createClient(env.SUPABASE_URL || env.VITE_SUPABASE_URL, env.SUPABASE_SERVICE_ROLE_KEY, {
  auth: { persistSession: false },
});

const existing = [];
const batchSize = 250;
for (let offset = 0;; offset += batchSize) {
  const { data, error } = await db.from("fincalc_blog_posts").select("*").order("id").range(offset, offset + batchSize - 1);
  if (error) throw error;
  existing.push(...data);
  if (data.length < batchSize) break;
}

const vite = await createServer({ server: { middlewareMode: true, hmr: false }, appType: "custom" });
try {
  const { exportWordPressGuides, exportWordPressPost } = await vite.ssrLoadModule("/src/entry-prerender.tsx");
  const guides = exportWordPressGuides();
  const guideSlugs = new Set(guides.map(guide => guide.slug));
  const posts = existing.filter(row => !guideSlugs.has(row.slug)).map(exportWordPressPost);
  if (existing.length !== posts.length) throw new Error("Existing guides and CMS posts have conflicting slugs.");
  writeFileSync(destination, JSON.stringify({ format: 1, posts: [...guides, ...posts] }), { mode: 0o600 });
  console.log(`Exported ${guides.length} existing guides and ${posts.length} CMS posts without changing the source.`);
} finally {
  await vite.close();
}
