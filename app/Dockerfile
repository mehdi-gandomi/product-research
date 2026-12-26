# Sefaresh Yar — dependency-free Node 22 app (no npm install, no native bindings).
# Base is Debian slim (glibc), not Alpine (musl): the dadban build broke on
# musl/native-binding mismatches, and glibc keeps this image consistent with
# tarfandyar/dadban if a native dependency is ever added. Do not switch back
# to alpine without checking native deps first.
FROM node:22-bookworm-slim
ENV NODE_ENV=production HOST=0.0.0.0 PORT=3000 DB_FILE=/data/sefareshyar.db BACKUP_DIR=/data/backups
WORKDIR /app
COPY package.json ./
COPY src ./src
COPY public ./public
RUN mkdir -p /data/backups && chown -R node:node /app /data
USER node
VOLUME ["/data"]
EXPOSE 3000
# bookworm-slim has no wget/curl; use node's built-in fetch.
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
  CMD node -e "fetch('http://127.0.0.1:3000/api/health').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"
CMD ["node", "src/server.js"]
