# Rendu Chromium et proxy de sortie partagent cette image, avec des commandes différentes.
FROM node:24-bookworm-slim
LABEL org.opencontainers.image.source=https://github.com/n-ramos/DomainPilot org.opencontainers.image.licenses=AGPL-3.0-only
ENV NODE_ENV=production PLAYWRIGHT_BROWSERS_PATH=/opt/browsers
WORKDIR /srv
COPY package.json package-lock.json .npmrc ./
RUN npm ci --omit=dev --no-audit --no-fund \
    && node_modules/.bin/playwright-core install --with-deps --only-shell chromium \
    && rm -rf /var/lib/apt/lists/* /root/.npm
COPY guard.mjs egress.mjs server.mjs ./
USER node
EXPOSE 3300 3128
CMD ["node", "server.mjs"]
