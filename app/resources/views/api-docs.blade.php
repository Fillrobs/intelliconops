@php
    $deploymentAppearance = \App\Support\DeploymentAppearance::forHost(request()->getHost());
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>API docs · IntelliconOps</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset($deploymentAppearance['favicon']) }}?v=20260814-environment-v2">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.20.0/swagger-ui.css">
    <style>
        html { box-sizing: border-box; overflow-y: scroll; }
        *, *:before, *:after { box-sizing: inherit; }
        body { margin: 0; background: #fafafa; }
        .swagger-ui .topbar { background: #1a1a2e; }
        .swagger-ui .topbar .download-url-wrapper .select-label { color: #e0e0e0; }
    </style>
</head>
<body>
<div id="swagger-ui"></div>
<script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.20.0/swagger-ui-bundle.js" crossorigin></script>
<script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.20.0/swagger-ui-standalone-preset.js" crossorigin></script>
<script>
    SwaggerUIBundle({
        url: "/api/openapi.json",
        dom_id: "#swagger-ui",
        deepLinking: true,
        presets: [SwaggerUIBundle.presets.apis, SwaggerUIStandalonePreset],
        layout: "StandaloneLayout",
    });
</script>
</body>
</html>
