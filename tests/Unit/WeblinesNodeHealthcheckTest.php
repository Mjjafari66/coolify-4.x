<?php

// Weblines: health check in an image that has Node but no curl, wget or python3 (node:22-slim).

it('falls back to node only when the other tools are missing', function () {
    $command = buildHttpHealthcheckShell('http://localhost:3000/health');

    expect($command)->toStartWith("curl -s -X 'GET' -f 'http://localhost:3000/health'")
        ->toContain('|| { ( ! command -v curl && ! command -v wget && ! command -v python3 ) > /dev/null 2>&1 && node -e')
        ->toContain("fetch('http://localhost:3000/health',{method:'GET',redirect:'manual'})")
        ->toEndWith('; } || exit 1');
});

it('does not run node after another tool passed', function () {
    // Same precedence for && and || in sh: without the braces a passing curl went on to node.
    $dir = sys_get_temp_dir().'/wl-hc-'.uniqid();
    mkdir($dir);
    file_put_contents("$dir/curl", "#!/bin/sh\nexit 0\n");
    file_put_contents("$dir/node", "#!/bin/sh\necho NODE\nexit 1\n");
    chmod("$dir/curl", 0755);
    chmod("$dir/node", 0755);
    exec("PATH=$dir /bin/sh -c ".escapeshellarg(buildHttpHealthcheckShell('http://localhost/')), $output, $code);

    expect($code)->toBe(0)->and($output)->toBe([]);
});

it('never puts an odd method into the node script', function () {
    expect(buildHttpHealthcheckShell('http://localhost/', "GET'});evil("))->toContain("{method:'GET',redirect");
});
