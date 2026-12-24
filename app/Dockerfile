FROM node:22-alpine
ENV NODE_ENV=production HOST=0.0.0.0 PORT=3000 DB_FILE=/data/sefareshyar.db BACKUP_DIR=/data/backups
WORKDIR /app
COPY package.json ./
COPY src ./src
COPY public ./public
RUN mkdir -p /data/backups && chown -R node:node /app /data
USER node
VOLUME ["/data"]
EXPOSE 3000
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
  CMD wget -qO- http://127.0.0.1:3000/api/health || exit 1
CMD ["node", "src/server.js"]
