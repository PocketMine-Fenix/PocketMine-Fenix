# Docker image

The image builds the server from this source folder, so it runs a **development build**. There is no published image.
The commands below are checked in CI (`.github/workflows/docker.yml`): the image builds and the server starts. Joining
it with a real Minecraft client has not been tested.

## Build

From the root of the repository:

```
docker build -f docker/Dockerfile --build-arg GIT_HASH=$(git rev-parse HEAD) -t pocketmine-fenix .
```

## Run

```
mkdir data plugins
sudo chown 1000:1000 data plugins
docker run -it --name fenix \
  -p 19132:19132/udp -p 19132:19132/tcp -p 19140-19150:19140-19150/udp \
  -v "$PWD/data:/data" -v "$PWD/plugins:/plugins" \
  -e POCKETMINE_ARGS="--settings.enable-dev-builds=1" \
  pocketmine-fenix
```

Current Minecraft versions connect over NetherNet: they sign in over TCP port 19132 and then use further UDP ports. A
container only passes on the ports you publish, so after the first start stop the server and set these in
`data/pocketmine.yml`, under `transport.nethernet`:

```yaml
    port-range: [19140, 19150]
    advertise-addresses:
    - 203.0.113.10
```

Use the address players connect to (your public or LAN address) instead of `203.0.113.10`. Clients that still use RakNet
need only UDP port 19132.

## Environment variables

| Variable | Description |
|----------|-------------|
| `POCKETMINE_ARGS` | Extra arguments passed to the server on startup |

`POCKETMINE_PLUGINS` used to download plugins from Poggit, which has shut down. Put plugin files in the `/plugins` volume.

## Notes

- The `Dockerfile` downloads a prebuilt PHP binary (see `PHP_BINARY_URL` in the `Dockerfile`).
- Worlds and settings live in the `/data` volume; keep it between runs.
