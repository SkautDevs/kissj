# Release prerequisites

- **Quay.** Set repository secrets `REGISTRY_USER` and `REGISTRY_PASSWORD` with push access to `quay.io/kissj/php-ubi` and `quay.io/kissj/caddy-ubi`.
- **GitHub App.** Install it on `SkautDevs/deployments` with Contents write access and permission to push to `main`.
- **GitHub Environments.** Restrict `staging` to the `staging` branch and `production` to `master`. In each Environment, set `GITOPS_APP_ID` to the numeric App ID and store the PEM key as the secret `GITOPS_APP_PRIVATE_KEY`.
- **Argo CD.** Give `kissj-staging` and `kissj-production` read access to their respective Kustomize overlays, `kissj/staging` and `kissj/production`. Configure the Dex `github-actions` connector to trust GitHub Actions OIDC and grant each Environment’s identity `get` and `sync` on its own application.
- **Sentry.** Optionally set the repository secret `SENTRY_AUTH_TOKEN` to a Sentry organisation auth token (Settings → Developer Settings → Organization Tokens in `skautdevs`; its fixed CI scope covers releases and deploys). Without it, the deploy skips the Sentry release record.
