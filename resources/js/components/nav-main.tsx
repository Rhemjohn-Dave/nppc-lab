import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn, toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

const navButtonClass =
    'h-9 gap-2.5 rounded-md px-2.5 text-xs font-medium text-blue-100/85 transition-colors hover:bg-white/10 hover:text-white data-[active=true]:bg-white/15 data-[active=true]:font-semibold data-[active=true]:text-white data-[active=true]:shadow-[inset_0_0_0_1px_rgba(255,255,255,0.2)] [&>svg]:size-4 [&>svg]:text-blue-200/75 data-[active=true]:[&>svg]:text-white group-data-[collapsible=icon]:mx-auto group-data-[collapsible=icon]:size-10! group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:gap-0! group-data-[collapsible=icon]:px-0! group-data-[collapsible=icon]:[&>svg]:size-5!';

function itemPath(item: NavItem): string {
    return toUrl(item.href);
}

function itemMatchPath(item: NavItem): string {
    return item.activeMatch ? toUrl(item.activeMatch) : itemPath(item);
}

function pathMatches(
    currentPath: string,
    target: string,
    startsWith = false,
): boolean {
    if (startsWith) {
        return (
            currentPath === target ||
            currentPath.startsWith(target.endsWith('/') ? target : `${target}/`)
        );
    }

    return currentPath === target;
}

function childIsActive(
    currentPath: string,
    child: NavItem,
    parentPath: string,
): boolean {
    const matchPath = itemMatchPath(child);
    // Parent queue routes (e.g. `/receiving`) must not steal active from children.
    const startsWith = matchPath !== parentPath;

    return pathMatches(currentPath, matchPath, startsWith);
}

function NavLeaf({
    item,
    isActive,
}: {
    item: NavItem;
    isActive: boolean;
}) {
    return (
        <SidebarMenuItem className="group-data-[collapsible=icon]:flex group-data-[collapsible=icon]:justify-center">
            <SidebarMenuButton
                asChild
                isActive={isActive}
                tooltip={{ children: item.title }}
                className={navButtonClass}
            >
                <Link href={item.href} prefetch>
                    {item.icon && <item.icon />}
                    <span className="flex-1 truncate group-data-[collapsible=icon]:hidden">
                        {item.title}
                    </span>
                    {isActive ? (
                        <span
                            className="size-1.5 shrink-0 rounded-full bg-white group-data-[collapsible=icon]:hidden"
                            aria-hidden="true"
                        />
                    ) : null}
                </Link>
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}

function NavBranch({
    item,
    currentPath,
}: {
    item: NavItem;
    currentPath: string;
}) {
    const children = item.children ?? [];
    const parentPath = itemPath(item);
    const childActive = children.some((child) =>
        childIsActive(currentPath, child, parentPath),
    );
    const exactParent = pathMatches(currentPath, parentPath, false);
    const underParent = exactParent || childActive;
    const parentActive = exactParent && !childActive;
    const [open, setOpen] = useState(underParent);

    useEffect(() => {
        if (underParent) {
            setOpen(true);
        }
    }, [underParent]);

    return (
        <Collapsible
            open={open}
            onOpenChange={setOpen}
            className="group/collapsible"
            asChild
        >
            <SidebarMenuItem className="group-data-[collapsible=icon]:flex group-data-[collapsible=icon]:justify-center">
                <CollapsibleTrigger asChild>
                    <SidebarMenuButton
                        tooltip={{ children: item.title }}
                        isActive={parentActive}
                        className={cn(
                            navButtonClass,
                            (open || childActive) &&
                                !parentActive &&
                                'font-semibold text-white [&>svg]:text-white',
                        )}
                    >
                        {item.icon && <item.icon />}
                        <span className="flex-1 truncate group-data-[collapsible=icon]:hidden">
                            {item.title}
                        </span>
                        <ChevronRight
                            className={cn(
                                'ml-auto size-3.5 shrink-0 text-blue-200/70 transition-transform group-data-[collapsible=icon]:hidden',
                                open && 'rotate-90',
                            )}
                        />
                    </SidebarMenuButton>
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <SidebarMenuSub className="mx-0 ml-3.5 border-l border-white/15 px-0 pl-2.5 group-data-[collapsible=icon]:hidden">
                        {children.map((child) => {
                            const active = childIsActive(
                                currentPath,
                                child,
                                parentPath,
                            );

                            return (
                                <SidebarMenuSubItem key={child.title}>
                                    <SidebarMenuSubButton
                                        asChild
                                        isActive={active}
                                        size="sm"
                                        className="h-8 gap-2 rounded-md px-2.5 text-xs font-medium text-blue-100/80 hover:bg-white/10 hover:text-white data-[active=true]:bg-white/15 data-[active=true]:font-semibold data-[active=true]:text-white data-[active=true]:shadow-[inset_0_0_0_1px_rgba(255,255,255,0.2)] [&>svg]:size-3.5 [&>svg]:text-blue-200/70 data-[active=true]:[&>svg]:text-white"
                                    >
                                        <Link href={child.href} prefetch>
                                            {child.icon && <child.icon />}
                                            <span className="truncate">
                                                {child.title}
                                            </span>
                                            {active ? (
                                                <span
                                                    className="ml-auto size-1.5 shrink-0 rounded-full bg-nppc-900 group-data-[collapsible=icon]:hidden"
                                                    aria-hidden="true"
                                                />
                                            ) : null}
                                        </Link>
                                    </SidebarMenuSubButton>
                                </SidebarMenuSubItem>
                            );
                        })}
                    </SidebarMenuSub>
                </CollapsibleContent>
            </SidebarMenuItem>
        </Collapsible>
    );
}

export function NavMain({
    items = [],
    label = 'Platform',
}: {
    items: NavItem[];
    label?: string;
}) {
    const { currentUrl, isCurrentUrl } = useCurrentUrl();

    if (items.length === 0) {
        return null;
    }

    return (
        <SidebarGroup className="px-3 py-0 group-data-[collapsible=icon]:px-0">
            <SidebarGroupLabel className="mb-1.5 px-2 text-[10px] font-semibold tracking-wider text-blue-200/65 uppercase">
                {label}
            </SidebarGroupLabel>
            <SidebarMenu className="gap-0.5 group-data-[collapsible=icon]:items-center group-data-[collapsible=icon]:gap-1.5">
                {items.map((item) =>
                    item.children && item.children.length > 0 ? (
                        <NavBranch
                            key={item.title}
                            item={item}
                            currentPath={currentUrl}
                        />
                    ) : (
                        <NavLeaf
                            key={item.title}
                            item={item}
                            isActive={isCurrentUrl(item.href)}
                        />
                    ),
                )}
            </SidebarMenu>
        </SidebarGroup>
    );
}
