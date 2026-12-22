<?php

// Weblines: apk through the build mirror (bale-server, 2026-12-18).

beforeEach(function () {
    putenv('WEBLINES_BUILD_MIRROR');
    putenv('WEBLINES_ALPINE_MIRROR');
});

it('rewrites both Alpine CDN hosts to the mirror', function () {
    $run = weblinesAlpineMirrorRun();
    expect($run)->toStartWith('RUN [ ! -w /etc/apk/repositories ] ||')
        ->toContain("s#https?://(dl-cdn\\.alpinelinux\\.org/alpine|cdn\\.alpinelinux\\.org)/#https://mirror.weblines.ir/alpine/#")
        ->toEndWith('|| true');
});

it('is off with the mirror or by its own switch', function () {
    putenv('WEBLINES_ALPINE_MIRROR=off');
    expect(weblinesAlpineMirrorRun())->toBeNull();
    putenv('WEBLINES_ALPINE_MIRROR');
    putenv('WEBLINES_BUILD_MIRROR=off');
    expect(weblinesAlpineMirrorRun())->toBeNull();
});

it('adds the line after every Alpine FROM only', function () {
    $run = 'RUN mirror';
    $dockerfile = implode("\n", [
        'FROM node:22-alpine AS build',
        'RUN apk add --no-cache ffmpeg',
        'FROM --platform=linux/amd64 python:3.12-alpine3.24',
        'FROM build AS runner',
        'FROM debian:bookworm-slim',
        'FROM ${BASE_IMAGE}',
        'FROM alpine',
        'FROM ghcr.io/acme/alpine-tools@sha256:abc',
    ]);
    expect(weblinesAddAlpineMirror($dockerfile, $run))->toBe(implode("\n", [
        'FROM node:22-alpine AS build',
        'RUN mirror',
        'RUN apk add --no-cache ffmpeg',
        'FROM --platform=linux/amd64 python:3.12-alpine3.24',
        'RUN mirror',
        'FROM build AS runner',
        'FROM debian:bookworm-slim',
        'FROM ${BASE_IMAGE}',
        'FROM alpine',
        'RUN mirror',
        'FROM ghcr.io/acme/alpine-tools@sha256:abc',
        'RUN mirror',
    ]));
});

it('does not add the line twice, and leaves other files alone', function () {
    $once = weblinesAddAlpineMirror("FROM node:22-alpine\nCMD node", 'RUN mirror');
    expect(weblinesAddAlpineMirror($once, 'RUN mirror'))->toBe($once);
    expect(weblinesAddAlpineMirror("FROM node:22-slim\nCMD node", 'RUN mirror'))->toBe("FROM node:22-slim\nCMD node");
    expect(weblinesAddAlpineMirror("FROM node:22-alpine", null))->toBe('FROM node:22-alpine');
});
