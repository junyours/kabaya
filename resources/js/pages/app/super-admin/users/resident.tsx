import AppLayout from "@/layouts/app-layout";
import { ReactNode } from "react";

export default function Resident() {
    return <div>resident</div>;
}

Resident.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
