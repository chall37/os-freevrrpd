#!/bin/sh
#
# Build script for os-freevrrpd plugin
#
# This script builds:
#   1. freevrrpd daemon from submodule (requires FreeBSD build environment)
#   2. The plugin package with freevrrpd.pkg embedded
#
# Usage:
#   ./build.sh              # Build everything
#   ./build.sh plugin-only  # Skip freevrrpd build, use existing .pkg
#

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
FREEVRRPD_DIR="$SCRIPT_DIR/freevrrpd"
EMBED_DIR="$SCRIPT_DIR/src/share/freevrrpd"
FREEVRRPD_PKG="$EMBED_DIR/freevrrpd.pkg"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

info() {
    printf "${GREEN}==>${NC} %s\n" "$1"
}

warn() {
    printf "${YELLOW}WARNING:${NC} %s\n" "$1"
}

error() {
    printf "${RED}ERROR:${NC} %s\n" "$1"
    exit 1
}

# Ensure submodule is initialized
if [ ! -f "$FREEVRRPD_DIR/Makefile" ]; then
    info "Initializing freevrrpd submodule..."
    git submodule update --init --recursive
fi

# Build freevrrpd unless plugin-only mode
if [ "$1" != "plugin-only" ]; then
    info "Building freevrrpd daemon..."

    # Check if we're on FreeBSD
    if [ "$(uname)" != "FreeBSD" ]; then
        warn "Not on FreeBSD - cannot build freevrrpd natively"
        warn "Options:"
        warn "  1. Build on a FreeBSD system and copy freevrrpd.pkg here"
        warn "  2. Use './build.sh plugin-only' if you already have freevrrpd.pkg"

        if [ -f "$FREEVRRPD_PKG" ]; then
            warn "Found existing $FREEVRRPD_PKG - continuing with plugin-only build"
        else
            error "No freevrrpd.pkg found. Build on FreeBSD first or provide pre-built package."
        fi
    else
        # Build freevrrpd on FreeBSD
        cd "$FREEVRRPD_DIR"
        make clean || true
        make

        # Create package
        # TODO: This needs the freevrrpd Makefile to support 'make package'
        # For now, assume it creates freevrrpd.pkg
        if [ -f "freevrrpd.pkg" ]; then
            mkdir -p "$EMBED_DIR"
            cp freevrrpd.pkg "$FREEVRRPD_PKG"
            info "freevrrpd.pkg copied to $EMBED_DIR"
        else
            error "freevrrpd build did not produce freevrrpd.pkg"
        fi

        cd "$SCRIPT_DIR"
    fi
fi

# Verify freevrrpd.pkg exists
if [ ! -f "$FREEVRRPD_PKG" ]; then
    error "freevrrpd.pkg not found at $FREEVRRPD_PKG"
fi

info "freevrrpd.pkg ready: $(ls -lh "$FREEVRRPD_PKG" | awk '{print $5}')"

# Build plugin package
info "Building os-freevrrpd plugin..."

# Check if we're in the plugins repo structure
if [ -f "../../Mk/plugins.mk" ]; then
    info "Building with OPNsense plugins.mk..."
    make package
else
    warn "Not in OPNsense plugins repo structure"
    warn "Creating standalone package..."

    # Standalone package creation
    PLUGIN_NAME="os-freevrrpd"
    PLUGIN_VERSION=$(grep 'PLUGIN_VERSION=' Makefile | cut -d= -f2 | tr -d '[:space:]')
    PLUGIN_REVISION=$(grep 'PLUGIN_REVISION=' Makefile | cut -d= -f2 | tr -d '[:space:]')
    PKG_NAME="${PLUGIN_NAME}-${PLUGIN_VERSION}_${PLUGIN_REVISION}.pkg"

    # Create staging directory
    STAGING="$SCRIPT_DIR/.staging"
    rm -rf "$STAGING"
    mkdir -p "$STAGING"

    # Copy plugin files
    cp -R src/* "$STAGING/"

    # Copy install scripts
    mkdir -p "$STAGING/+SCRIPTS"
    cp +POST_INSTALL "$STAGING/+SCRIPTS/" 2>/dev/null || true
    cp +POST_DEINSTALL "$STAGING/+SCRIPTS/" 2>/dev/null || true

    # Create +MANIFEST
    cat > "$STAGING/+MANIFEST" << EOF
name: ${PLUGIN_NAME}
version: ${PLUGIN_VERSION}_${PLUGIN_REVISION}
origin: opnsense/${PLUGIN_NAME}
comment: FreeVRRPd - RFC 2338 VRRP Implementation
maintainer: chall37@users.noreply.github.com
www: https://github.com/chall37/os-freevrrpd
prefix: /usr/local
EOF

    # Build with pkg create
    if command -v pkg >/dev/null 2>&1; then
        cd "$STAGING"
        pkg create -M +MANIFEST -r . -o "$SCRIPT_DIR"
        cd "$SCRIPT_DIR"
        info "Package created: $PKG_NAME"
    else
        error "pkg tool not available - cannot create package on this system"
    fi

    rm -rf "$STAGING"
fi

info "Build complete!"
