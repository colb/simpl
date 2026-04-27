#!/bin/bash
# simpl blog CMS — build script
# Minifie le CSS pour la production.
# Usage: bash build.sh

CSS_SRC="assets/style.css"
CSS_MIN="assets/style.min.css"

python3 -c "
import re, sys
with open('$CSS_SRC') as f: css = f.read()
css = re.sub(r'/\*[\s\S]*?\*/', '', css)
css = re.sub(r'\s*\{\s*', '{', css)
css = re.sub(r'\s*\}\s*', '}', css)
css = re.sub(r'\s*;\s*', ';', css)
css = re.sub(r'\s*:\s*', ':', css)
css = re.sub(r'\s*,\s*', ',', css)
css = re.sub(r'\s+', ' ', css)
css = re.sub(r';}', '}', css)
with open('$CSS_MIN', 'w') as f: f.write(css.strip())
src = len(open('$CSS_SRC').read())
out = len(css.strip())
print(f'CSS: {src} → {out} bytes ({100-out*100//src}% reduction)')
"

echo "Build done."
