#!/usr/bin/env node
import { GoogleDriveService } from './GoogleDriveService.js';

function printUsage(): void {
  console.log(`Usage: open-gdrive <command> [options]

Commands:
  quota                                Show Drive storage quota
  search <query>                       Search files with a Drive query
  upload <file> <folder>               Upload a local file to a Drive folder
  sync <localDir> <remoteFolder>       Sync a local directory to Drive [--prune]
  doctor                               Run diagnostics and check Drive connectivity

Options:
  --credentials <path>   Path to credentials.json (default: $GDRIVE_CREDENTIALS_PATH or ./credentials.json)
  --token <path>         Path to token.json (default: $GDRIVE_TOKEN_PATH or ./token.json)
  --prune                Delete local files after MD5-verified sync
  -h, --help             Show this help message`);
}

interface ParsedArgs {
  credentialsPath: string;
  tokenPath: string;
  prune: boolean;
  help: boolean;
  positional: string[];
}

function parseArgs(argv: string[]): ParsedArgs {
  let credentialsFlag: string | undefined;
  let tokenFlag: string | undefined;
  let prune = false;
  let help = false;
  const positional: string[] = [];

  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i]!;
    if (arg === '-h' || arg === '--help') {
      help = true;
    } else if (arg === '--prune') {
      prune = true;
    } else if (arg === '--credentials' && i + 1 < argv.length) {
      credentialsFlag = argv[++i];
    } else if (arg.startsWith('--credentials=')) {
      credentialsFlag = arg.slice('--credentials='.length);
    } else if (arg === '--token' && i + 1 < argv.length) {
      tokenFlag = argv[++i];
    } else if (arg.startsWith('--token=')) {
      tokenFlag = arg.slice('--token='.length);
    } else {
      positional.push(arg);
    }
  }

  return {
    credentialsPath: credentialsFlag ?? process.env.GDRIVE_CREDENTIALS_PATH ?? 'credentials.json',
    tokenPath: tokenFlag ?? process.env.GDRIVE_TOKEN_PATH ?? 'token.json',
    prune,
    help,
    positional,
  };
}

async function main(): Promise<void> {
  const args = parseArgs(process.argv.slice(2));
  const [command, ...rest] = args.positional;

  if (args.help || !command) {
    printUsage();
    process.exit(args.help ? 0 : 1);
  }

  const drive = new GoogleDriveService(args.credentialsPath, args.tokenPath);

  switch (command) {
    case 'quota': {
      const quota = await drive.getStorageQuota();
      console.log(JSON.stringify(quota, null, 2));
      break;
    }
    case 'search': {
      const query = rest.join(' ').trim();
      if (!query) {
        console.error('Error: search requires a <query> argument.');
        process.exit(1);
      }
      const result = await drive.searchFiles(query);
      console.log(JSON.stringify(result.files, null, 2));
      break;
    }
    case 'upload': {
      const [filePath, folderName] = rest;
      if (!filePath || !folderName) {
        console.error('Error: upload requires <file> and <folder> arguments.');
        process.exit(1);
      }
      const uploaded = await drive.uploadFile(filePath, folderName);
      console.log(JSON.stringify(uploaded, null, 2));
      break;
    }
    case 'sync': {
      const [localDir, remoteFolder] = rest;
      if (!localDir || !remoteFolder) {
        console.error('Error: sync requires <localDir> and <remoteFolder> arguments.');
        process.exit(1);
      }
      const summary = await drive.syncDirectory(localDir, remoteFolder, {
        pruneVerified: args.prune,
      });
      console.log(JSON.stringify(summary, null, 2));
      break;
    }
    case 'doctor': {
      const health = await drive.checkHealth();
      console.log(JSON.stringify(health, null, 2));
      if (!health.driveConnected || health.errors.length > 0) {
        process.exit(1);
      }
      break;
    }
    default: {
      console.error(`Unknown command: ${command}`);
      printUsage();
      process.exit(1);
    }
  }
}

main().catch((err: unknown) => {
  console.error(err instanceof Error ? err.message : String(err));
  process.exit(1);
});
