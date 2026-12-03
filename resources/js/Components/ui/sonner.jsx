import { Toaster as Sonner } from "sonner";
import { CircleCheckIcon, InfoIcon, TriangleAlertIcon, CircleAlertIcon, Loader2Icon } from "lucide-react"

// Light mode only, so no next-themes lookup.
const Toaster = ({
  ...props
}) => {
  return (
    <Sonner
      theme="light"
      className="toaster group"
      icons={{
        success: (
          <CircleCheckIcon className="size-4" />
        ),
        info: (
          <InfoIcon className="size-4 text-brand" />
        ),
        warning: (
          <TriangleAlertIcon className="size-4" />
        ),
        error: (
          <CircleAlertIcon className="size-4" />
        ),
        loading: (
          <Loader2Icon className="size-4 animate-spin" />
        ),
      }}
      style={
        {
          "--normal-bg": "var(--popover)",
          "--normal-text": "var(--popover-foreground)",
          "--normal-border": "var(--border)",
          "--border-radius": "var(--radius)"
        }
      }
      toastOptions={{
        classNames: {
          toast: "cn-toast items-start! pr-9! font-sans!",
          title: "font-semibold!",
          description: "text-xs! text-inherit!",
          icon: "mt-0.5!",
          // The x sits inside the toast, on the right.
          closeButton:
            "top-2! right-2! left-auto! transform-none! border-0! bg-transparent! text-inherit! hover:bg-foreground/10!",
          success: "border-toast-success-border! bg-toast-success-bg! text-toast-success!",
          error: "border-toast-error-border! bg-toast-error-bg! text-toast-error!",
        },
      }}
      {...props}
    />
  );
}

export { Toaster }
