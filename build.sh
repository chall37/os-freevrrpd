#!/bin/sh
#
# Build script for os-freevrrpd plugin
#
# Builds freevrrpd from submodule and copies files into plugin src tree,
# then builds the plugin package with everything included.
#
# Usage:
#   ./build.sh              # Build everything
#   ./build.sh plugin-only  # Skip freevrrpd build, use existing files
#

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
FREEVRRPD_DIR="$SCRIPT_DIR/freevrrpd"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m'

info() { printf "${GREEN}==>${NC} %s\n" "$1"; }
warn() { printf "${YELLOW}WARNING:${NC} %s\n" "$1"; }
error() { printf "${RED}ERROR:${NC} %s\n" "$1"; exit 1; }

# Ensure submodule is initialized
if [ ! -f "$FREEVRRPD_DIR/Makefile" ]; then
    info "Initializing freevrrpd submodule..."
    git submodule update --init --recursive
fi

# Build freevrrpd unless plugin-only mode
if [ "$1" != "plugin-only" ]; then
    info "Building freevrrpd daemon..."

    if [ "$(uname)" != "FreeBSD" ]; then
        error "Must build on FreeBSD"
    fi

    cd "$FREEVRRPD_DIR"
    make clean || true
    make

    # Copy built files to build/ directory
    info "Copying freevrrpd files to build/..."
    mkdir -p "$SCRIPT_DIR/build/sbin"
    mkdir -p "$SCRIPT_DIR/build/etc/rc.d"
    mkdir -p "$SCRIPT_DIR/build/share/man/man8"

    cp freevrrpd "$SCRIPT_DIR/build/sbin/"
    cp rc.d/freevrrpd "$SCRIPT_DIR/build/etc/rc.d/"
    cp freevrrpd.8.gz "$SCRIPT_DIR/build/share/man/man8/" 2>/dev/null || gzip -c freevrrpd.8 > "$SCRIPT_DIR/build/share/man/man8/freevrrpd.8.gz"

    cd "$SCRIPT_DIR"
    info "freevrrpd files ready in build/"
fi

# Verify freevrrpd binary exists
if [ ! -f "$SCRIPT_DIR/build/sbin/freevrrpd" ]; then
    error "freevrrpd binary not found in build/sbin/"
fi

# Build plugin package
info "Building os-freevrrpd plugin..."

if [ ! -f "../../Mk/plugins.mk" ]; then
    error "Must be run from within OPNsense plugins repo (expecting ../../Mk/plugins.mk)"
fi

info "Building with OPNsense plugins.mk..."
make package

info "Build complete!"
