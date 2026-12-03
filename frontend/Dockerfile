# Web server for the server (docker-compose.prod.yml): builds the app and
# serves it with Caddy, which also forwards /api to the backend and gets the
# HTTPS certificate. The configuration is deploy/Caddyfile.
FROM node:22-slim AS build
WORKDIR /src
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
# The app calls /api on its own address (VITE_API_URL unset).
RUN npm run build

FROM caddy:2-alpine
COPY --from=build /src/dist /srv
