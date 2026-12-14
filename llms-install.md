# Installing Kirki MCP (guide for Cline and other MCP clients)

Kirki MCP is **not a package you download and run locally**. It is a free WordPress plugin (GPL-2.0-or-later) that runs on the user's own WordPress site. The official WordPress **MCP Adapter** plugin exposes it as a remote MCP server over Streamable HTTP. Do not try to install it from npm or PyPI, or clone and run this repository as a server.

You cannot install a WordPress plugin for the user. Your job is to check what is already installed, tell the user what is missing, and then add the remote server to the MCP settings.

## 1. Check the prerequisites with the user

The site needs all of these:

- WordPress 6.9 or newer, PHP 7.4 or newer
- The **MCP Adapter** plugin (https://wordpress.org/plugins/mcp-adapter/), active
- **Kirki** 6.4.x, active (the released Kirki MCP 0.5.0 is tested with Kirki 6.4.3; on Kirki 6.4.6 the released 0.5.0 returns an error from kirki-mcp/get-site-context)
- **Kirki MCP** itself, from the release zip: https://github.com/saaduddinsony/Kirki-MCP/releases
- Optional: Kirki Pro, Kirki eCommerce 1.0.x, Kirki WooCommerce Bridge 1.0.x (needs WooCommerce)

If the user has not installed these, point them to the "Install on a live site" section of the README and stop until they confirm.

## 2. Get the endpoint and credentials from the user

- Endpoint: `https://SITE/wp-json/mcp/mcp-adapter-default-server` (also shown on **Settings → Kirki MCP**).
- Credentials: a WordPress **Application Password** created under **Users → Profile → Application Passwords**. Ask the user for the WordPress username and that application password. Never write a real password into a file that gets committed.

## 3. Add the server to Cline

Add this to Cline's MCP settings (`cline_mcp_settings.json`), replacing the placeholders:

```json
{
  "mcpServers": {
    "kirki": {
      "type": "streamableHttp",
      "url": "https://YOUR_SITE_URL/wp-json/mcp/mcp-adapter-default-server",
      "headers": {
        "Authorization": "Basic YOUR_BASIC_CREDENTIAL"
      },
      "disabled": false,
      "autoApprove": []
    }
  }
}
```

`YOUR_BASIC_CREDENTIAL` is Base64 of `YOUR_USERNAME:YOUR_APP_PASSWORD`. Configs for other clients are in `examples/clients/`.

If the client only supports local stdio servers, use `@automattic/mcp-wordpress-remote` as a proxy (see `examples/clients/stdio-mcp-wordpress-remote.json`).

## 4. Verify

The server exposes three meta-tools: `mcp-adapter-discover-abilities`, `mcp-adapter-get-ability-info` and `mcp-adapter-execute-ability`. Call `mcp-adapter-discover-abilities`; the list should include abilities named `kirki-mcp/...`. Then run `kirki-mcp/get-site-context` through `mcp-adapter-execute-ability`.

If the endpoint returns 401, the application password or username is wrong, or the host strips the `Authorization` header.
